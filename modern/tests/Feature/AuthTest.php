<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_renders_with_microsoft_button_when_entra_configured(): void
    {
        config(['services.azure.client_id' => 'test-client-id']);

        $this->get('/login')
            ->assertOk()
            ->assertSee('Sign in with Microsoft');
    }

    public function test_microsoft_button_hidden_when_entra_not_configured(): void
    {
        config(['services.azure.client_id' => null, 'services.comet.local_login' => true]);

        $this->get('/login')
            ->assertOk()
            ->assertDontSee('Sign in with Microsoft')
            ->assertSee('name="password"', false);
    }

    public function test_login_page_explains_when_no_sign_in_method_is_configured(): void
    {
        config(['services.azure.client_id' => null, 'services.comet.local_login' => false]);

        $this->get('/login')->assertOk()->assertSee('Sign-in is not configured');
    }

    public function test_home_requires_authentication(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_local_break_glass_login_works_when_enabled(): void
    {
        config(['services.comet.local_login' => true]);

        $user = User::factory()->create([
            'auth_source' => 'local',
            'password' => 'secret-password',
            'enabled' => true,
        ]);

        $this->post('/auth/local', [
            'email' => $user->email,
            'password' => 'secret-password',
        ])->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    public function test_local_login_is_404_when_disabled(): void
    {
        config(['services.comet.local_login' => false]);

        $this->post('/auth/local', [
            'email' => 'x@y.z',
            'password' => 'whatever',
        ])->assertNotFound();
    }

    public function test_entra_accounts_cannot_use_local_login(): void
    {
        config(['services.comet.local_login' => true]);

        $user = User::factory()->create([
            'auth_source' => 'entra',
            'password' => 'secret-password',
        ]);

        $this->post('/auth/local', [
            'email' => $user->email,
            'password' => 'secret-password',
        ])->assertSessionHasErrors('auth');

        $this->assertGuest();
    }

    public function test_role_gates(): void
    {
        $mapper = User::factory()->create(['is_mapper' => true, 'enabled' => true]);
        $nobody = User::factory()->create(['enabled' => true]);
        $disabledAdmin = User::factory()->create(['is_portal_admin' => true, 'enabled' => false]);

        $this->assertTrue(Gate::forUser($mapper)->allows('map'));
        $this->assertFalse(Gate::forUser($mapper)->allows('admin'));
        $this->assertFalse(Gate::forUser($nobody)->allows('map'));
        $this->assertFalse(Gate::forUser($disabledAdmin)->allows('admin'));
    }

    private function fakeMicrosoftUser(string $oid, string $email, string $name = 'Dana Mapper'): void
    {
        $azure = (new SocialiteUser)->map(['id' => $oid, 'email' => $email, 'name' => $name, 'nickname' => null]);
        Socialite::shouldReceive('driver->user')->andReturn($azure);
    }

    public function test_first_microsoft_sign_in_creates_account_without_roles(): void
    {
        $this->fakeMicrosoftUser('11111111-1111-1111-1111-111111111111', 'new.person@phsa.ca');

        $this->get('/auth/callback')->assertRedirect(route('home'));

        $user = User::where('email', 'new.person@phsa.ca')->firstOrFail();
        $this->assertSame('entra', $user->auth_source);
        $this->assertFalse($user->is_mapper || $user->is_reviewer || $user->is_importer || $user->is_portal_admin);
        $this->assertAuthenticatedAs($user);
    }

    public function test_microsoft_sign_in_takes_over_local_account_with_same_email(): void
    {
        $local = User::factory()->create([
            'email' => 'dana@phsa.ca', 'auth_source' => 'local', 'enabled' => true,
            'is_mapper' => true, 'is_reviewer' => true, 'password' => 'old-password-123',
        ]);
        $this->fakeMicrosoftUser('22222222-2222-2222-2222-222222222222', 'Dana@PHSA.ca');

        $this->get('/auth/callback')->assertRedirect(route('home'));

        $this->assertSame(1, User::count());
        $local->refresh();
        $this->assertSame('entra', $local->auth_source);
        $this->assertSame('22222222-2222-2222-2222-222222222222', $local->entra_oid);
        $this->assertNull($local->password);
        $this->assertTrue($local->is_mapper && $local->is_reviewer);   // roles kept
        $this->assertAuthenticatedAs($local);
        $this->assertDatabaseHas('user_audits', ['user_id' => $local->id, 'field' => 'auth_source', 'new_value' => 'entra']);
    }

    public function test_disabled_local_account_stays_disabled_after_microsoft_sign_in(): void
    {
        User::factory()->create(['email' => 'gone@phsa.ca', 'auth_source' => 'local', 'enabled' => false]);
        $this->fakeMicrosoftUser('33333333-3333-3333-3333-333333333333', 'gone@phsa.ca');

        $this->get('/auth/callback')->assertRedirect(route('login'))->assertSessionHasErrors('auth');
        $this->assertGuest();
    }

    public function test_microsoft_sign_in_with_email_of_another_entra_account_is_refused(): void
    {
        User::factory()->create(['email' => 'taken@phsa.ca', 'auth_source' => 'entra', 'entra_oid' => '44444444-4444-4444-4444-444444444444']);
        $this->fakeMicrosoftUser('55555555-5555-5555-5555-555555555555', 'taken@phsa.ca');

        $this->get('/auth/callback')->assertRedirect(route('login'))->assertSessionHasErrors('auth');
        $this->assertSame(1, User::count());
        $this->assertGuest();
    }
}
