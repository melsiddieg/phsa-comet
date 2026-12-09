# COMET — resume guide

Everything needed to pick this project up on another machine. Read this first.

## TL;DR of where things stand (December 2026)

- **Two apps in this repo.** `public/` is the **legacy** procedural-PHP app.
  `modern/` is the **rebuild** (Laravel 12 + PostgreSQL 16) and the app going
  forward. All new work is in `modern/`.
- **Production is live** at `https://comet.phsa.ca` on a PHSA Ubuntu server
  (`/opt/comet`), built from `modern/docker/production/` (Debian image, Caddy
  with the PHSA certificate, local accounts). **`main` is the branch to deploy
  from** and uses the Debian image (the Alpine image cannot build on the PHSA
  network). The server was set up from `try/debian-base`, now merged into
  `main`; switch it with `git checkout main && git pull`.
- **The production database is empty**: no Cerner areas, no terms, no
  vocabulary. Next: legacy import, full Athena load, auto-map, backups, Entra.
  The ordered list is chapter 3 of `modern/docs/COMET-admin-guide.pdf`.
- **93 tests pass, Larastan clean.**
- **Guides:** `modern/docs/COMET-admin-guide.pdf`,
  `modern/docs/COMET-user-guide.pdf` (LaTeX sources in `modern/docs/guides/`).
- **Not yet tested end to end:** the production image with `pdo_mysql`, the
  legacy import through `compose.legacy.yaml`, and a **full Athena vocabulary
  load**. That is the job of the Linux test box — see the next section.

## Testing on a Linux box (current task)

Goal: run the **production stack** exactly as the server does, then do the
first-data steps the admin guide describes, with a full vocabulary.

Needs: Docker Engine + Compose v2.20+, git, and **at least 80 GB free** on the
disk that holds `/var/lib/docker` (full vocabulary + indexes + CSVs + dumps).

```bash
# 0. Code (from the machine that has the work pushed)
git clone git@github.com:melsiddieg/phsa-comet.git commet && cd commet   # main

# 1. Data from the old machine (git-ignored) — copy with scp/rsync:
#    db/init/shaye067_phsa_db1.sql   45 MB legacy dump (for the legacy import)
#    public/mr_data/*.txt            7.5 MB Cerner extracts (for the Import screen)
mkdir -p secrets vocab_data && openssl rand -hex 24 > secrets/pg_app_pw.txt && chmod 600 secrets/*

# 2. Settings
cd modern
cp docker/production/.env.production.example .env.production
#   APP_KEY=   <- docker run --rm php:8.4-cli php -r 'echo "base64:".base64_encode(random_bytes(32)),"\n";'
#   APP_URL=http://localhost:8080
#   HTTP_PORT=127.0.0.1:8080     (reach it from your laptop with: ssh -L 8080:localhost:8080 <box>)
#   COMET_OVERLAY=none           (no Caddy/TLS on a test box)
#   AUTH_LOCAL_LOGIN=1
#   LEGACY_DB_PASSWORD=<random>  and  LEGACY_DUMP=../../../db/init/shaye067_phsa_db1.sql
sudo ln -sf "$PWD/docker/production/comet" /usr/local/bin/comet
comet build && comet up -d && comet ps

# 3. Sign in at http://localhost:8080 as admin@comet.local / change-me-now
#    (forced password change)

# 4. Legacy import (admin guide ch. 5)
docker compose -f docker/production/compose.legacy.yaml --env-file .env.production up -d
docker compose -f docker/production/compose.legacy.yaml --env-file .env.production logs -f   # wait: "ready for connections" after 01-legacy.sql
comet exec app php artisan comet:migrate-legacy
comet exec app php artisan comet:verify-parity      # expect 0 / 0

# 5. Full vocabulary (admin guide ch. 6). Download the Athena zip on the box
#    (Athena emails a link; curl -L -o athena.zip '<link>'), then:
unzip athena.zip -d ../vocab_data/athena_full
comet exec app php artisan comet:load-vocab /vocab_data/athena_full --by="test"
comet exec app php artisan comet:vocab-status --search="essential hypertension"
comet exec app php artisan comet:auto-map --all && comet logs -f queue
```

What to check after step 5:

- Load time and disk use (`df -h`, `docker system df`) — record them for the
  admin guide's sizing section.
- Concept search quality on real terms (English, typo, French synonym).
- **Impact** shows real deprecations, not thousands of "missing" (many
  "missing" = a vocabulary was left out of the download).
- **OMOP Domains** is populated; **Mapping mode** shows sensible candidates.
- The **Import** screen sees `public/mr_data/*.txt`; run one import.
- Create a release and download its STCM.
- Run the test suite with the **dev** stack (the production image has no dev
  dependencies): `cd modern && docker compose up -d && docker compose exec app php artisan test`.
  Note the dev stack's own ports (8081) and container names (`comet_modern_*`).

## Data you must bring (all git-ignored — NOT in the clone)

A fresh `git clone` will **not** contain these. Copy them from this machine (or
re-obtain), into the same paths:

| Path | What | Needed for |
|------|------|-----------|
| `secrets/*.txt` | DB passwords (`db_root_pw`, `comet_app_pw`, `pg_app_pw`) | both stacks — **regenerate, see below** |
| `modern/.env` | Laravel env (`APP_KEY`, Entra, legacy-DB creds) | modern app — **recreate from `.env.example`** |
| `.env` | legacy stack env | legacy app only |
| `db/init/shaye067_phsa_db1.sql` | 45 MB legacy MySQL dump | only if you want `comet:migrate-legacy` / `comet:verify-parity` |
| `public/mr_data/*.txt` | Cerner MappingReport extracts | only if you want to test the import pipeline |
| `vocab_data/<dir>/` | Athena vocabulary download | **the main reason for the move** — download fresh on the new machine |

`secrets/` and env files are trivial to recreate. The three data artifacts
(legacy dump, mr_data, Athena download) are large/external — decide which you
need (see "Getting real data in" below).

## Fresh-machine bring-up (modern app)

Prereqs: `podman` (or Docker) + compose, `git`, ~30 GB free for a full vocab.

```bash
git clone git@github.com:melsiddieg/phsa-comet.git commet && cd commet

# 1. Secrets (values are arbitrary for local; pg one just has to be consistent)
mkdir -p secrets
openssl rand -hex 16 > secrets/pg_app_pw.txt
openssl rand -hex 16 > secrets/comet_app_pw.txt   # legacy stack only
openssl rand -hex 16 > secrets/db_root_pw.txt     # legacy stack only
chmod 600 secrets/*.txt

# 2. Modern env
cd modern
cp .env.example .env
mkdir -p ../vocab_data          # writable mount for Athena + converter output

# 3. Bring the stack up (nginx:8081, php-fpm 8.4, postgres 16, redis, queue worker)
podman-compose up -d --build    # or: docker compose up -d --build
podman exec comet_modern_app php artisan key:generate
podman exec comet_modern_app php artisan migrate --force
podman exec comet_modern_app php artisan db:seed --force   # break-glass admin

# 4. Log in at http://localhost:8081
#    Local sign-in (break-glass):  admin@comet.local  /  change-me-now
#    (COMET asks for a new password at first sign-in; see modern/docs/local-accounts.md)
```

At this point the app runs but has **no source terms and only the dev vocab
fixture**. Load real data next.

## Getting real data in

**A. Source terms (the Cerner "MR sheets") — pick one:**
- *From the legacy dump:* place `db/init/shaye067_phsa_db1.sql`, bring up the
  legacy stack (`docker compose up -d` at repo root), then bridge + migrate:
  ```bash
  podman network connect commet_comet_net comet_modern_app        # legacy net
  # set LEGACY_DB_HOST=comet_db and LEGACY_DB_PASSWORD in modern/.env
  podman exec comet_modern_app php artisan comet:migrate-legacy --fresh
  ```
  This loads ~189k terms + 16k maps and preserves ids for `comet:verify-parity`.
- *From MappingReport files:* place `public/mr_data/*.txt`, then use the
  **Import** UI (importer role) per sheet — queued, tracked in `import_runs`.

**B. The OMOP vocabulary (do this first for real testing):**

*Fastest real-vocab smoke test — no Athena account* (this is what's loaded on the
dev machine right now): the public OHDSI **Eunomia GiBleed** dataset via
`bin/eunomia_to_athena.py`. ~450 real concepts + 65k-row hierarchy, loads in
seconds. See "Quickest real-vocabulary test: OHDSI Eunomia" in
`modern/docs/vocab-refresh.md`.

For real coverage:
1. Download from <https://athena.ohdsi.org> (SNOMED, LOINC, RxNorm, UCUM, the
   sheet vocabularies…). Unzip into `vocab_data/<dir>/`.
   - *Staging on a NAS / external volume* (e.g. `/Volumes/mac_mini/vocab`): fine
     for the raw download, but on macOS the Podman VM can't read an SMB mount, so
     copy the subset's CSVs into the repo's `vocab_data/` to load. Note the real
     cap is **internal** disk (Postgres stores loaded concepts+indexes in its VM
     volume) — a small sample fits a tight disk, a full vocab needs tens of GB
     *internal*. See "Storing downloads on an external / NAS volume" in
     `modern/docs/vocab-refresh.md`.
2. Load it (staged, atomic swap):
   ```bash
   podman exec comet_modern_app php artisan comet:load-vocab /vocab_data/<dir> --by="you"
   podman exec comet_modern_app php artisan comet:vocab-status --search="a term"  # verify
   ```
3. Full procedure, **testing with a small real subset first**, and Canadian
   extensions (ICD-10-CA/CCI/SNOMED-CA/pCLOCD via the `comet:convert-cihi`
   converters): **`modern/docs/vocab-refresh.md`**.

   > **Just want to confirm it works?** Download only a few *small*
   > vocabularies from Athena (e.g. `CMS Place of Service`, `Medicare Specialty`,
   > `NUCC`, optionally `LOINC`; skip SNOMED/RxNorm/NDC/CPT4). Under ~500 MB, and
   > it exercises search, domain view, impact report, auto-map, and the Canadian
   > converters end to end. See the "Testing with a small real sample" section in
   > `modern/docs/vocab-refresh.md`.

**C. Precompute candidates** once vocab + terms are in:
```bash
podman exec comet_modern_app php artisan comet:auto-map --all   # queued
```
Then Mapping Mode opens with instant ranked candidates.

## Architecture (modern app) — the mental model

- **Stack:** Laravel 12 / PHP 8.4, Postgres 16, Redis (queue), Livewire 3.8
  (server-rendered, no SPA). Blade layouts: `layouts/app` (@yield) for
  controllers, `components/layouts/app` (slot) for full-page Livewire.
- **Auth:** Entra ID SSO via Socialite (`AuthController`), JIT provisioning with
  **zero roles** until an admin grants them; break-glass local admin gated by
  `AUTH_LOCAL_LOGIN`. Roles are four Gates (`map`/`import`/`review`/`admin`) in
  `AppServiceProvider`.
- **Schema (13 migrations):** `sheets` (+ `sheet_source_columns` normalizing the
  legacy 6 flat "spots"), `source_terms`/`source_term_codes`/`_attributes`,
  STCM-shaped `maps` (+ `equivalence`, nullable source snapshot for unlinked
  maps), append-only `map_audits`, `map_snapshots`, `map_candidates`,
  `releases`/`release_maps`, `import_runs`, `concepts`/`concept_synonyms`/
  `concept_relationships`/`concept_ancestors`/`vocabularies`/`vocab_meta`,
  `custom_concept_ids` (stable 2B ids), `custom` team columns on `source_terms`.
- **Key services (`modern/app/Services`):** `ConceptSearch` (hybrid trigram +
  tsvector + unaccent), `ConceptDetail`, `MapGuardrails` (CDM v5.4 rules),
  `MapAuditor`, `ReviewService`, `SheetProgress`, `TeamStats`, `ClaimService`,
  `MapExporter`, `ReleaseService`, `CustomIdAllocator`.
- **Artisan (`comet:*`):** `load-vocab`, `migrate-legacy`, `verify-parity`,
  `auto-map`, `convert-cihi`, `convert-cihi-maps`.
- **Screens:** home (progress + milestones + returned-to-you), Cerner Areas /
  sheet grid / Mapping Mode / term editor, OMOP Domains, Concepts browser,
  Review queue, Vocabulary Impact, Team dashboard, Import, Releases/Users admin,
  exports (STCM / Usagi / Exclusions / SDO).

## Roadmap — what's next (in rough priority)

1. **Load a full vocabulary and re-validate** (the move's purpose): after
   `load-vocab`, sanity-check search quality on real terms (incl. a French
   synonym), the OMOP-domain view populating, the impact report showing genuine
   deprecations, and `auto-map --all` producing good candidates. Tune
   `config('comet.search')` weights if needed.
2. **Turn on Entra SSO:** register the app in the tenant, fill `ENTRA_*` in
   `modern/.env`, set `AUTH_LOCAL_LOGIN=0`, change `BREAK_GLASS_PASSWORD`, and
   rotate the seeded break-glass password.
3. ~~Production compose stack~~ — done (`modern/docker/production/`). Still
   to do on the server: nightly `pg_dump` in cron and a tested restore.
4. **CI gap:** the GitHub Actions workflow runs tests on **SQLite**, so the
   Postgres-only search paths (`f_unaccent`, tsvector, `pg_trgm`) aren't
   exercised in CI. Add a Postgres service to the workflow and a
   `@requires pgsql` search test.
5. **Nice-to-haves / deferred:** richer hierarchy-browse UI off
   `concept_ancestors`; OpenSearch backend if pg search proves insufficient at
   scale; DQD-style quality checks on maps; per-mapper formal assignments (we
   chose lightweight claims). LLM-assisted suggestions were **explicitly
   declined** — keep mapping deterministic/lexical unless that changes.

## Known debts / gotchas

- The GitHub repo is `phsa-comet`, but a **local clone directory named
  `commet`** is what gives the legacy compose project its `commet_` prefix
  (hence `commet_comet_net` below). Rename the directory and that network
  name changes with it — update `LEGACY_DB_HOST`/network args accordingly.
- `*_CUSTOM.csv` files **must have a header row** (loader COPYs with
  `HEADER true`); the converters emit them, hand-made ones need them too.
- Two separate compose stacks: legacy at repo root (`comet_*`, net
  `commet_comet_net`), modern in `modern/` (`comet_modern_*`). `migrate-legacy`
  needs the app container bridged onto the legacy network.
- After changing the PHP Dockerfile, **rebuild the `queue` container too** — it
  shares the image; a stale queue worker silently fails jobs.
- The legacy app has `DEV_AUTH_BYPASS=1` (dev only) — irrelevant to the modern
  app, which has real auth.

## Test & verify (any machine)

```bash
podman exec comet_modern_app php artisan test                       # 93 tests
podman exec comet_modern_app vendor/bin/phpstan analyse --memory-limit=1G
podman exec comet_modern_app php artisan comet:verify-parity        # vs legacy (if loaded)
```

Guides: `modern/docs/mapper-guide.md`, `modern/docs/reviewer-guide.md`,
`modern/docs/vocab-refresh.md`.
