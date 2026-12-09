# COMET guides (LaTeX sources)

| Source | Output |
|---|---|
| `admin-guide.tex` | `../COMET-admin-guide.pdf` |
| `user-guide.tex` | `../COMET-user-guide.pdf` |

Both use `comet-guide.sty` (brand colours, callout boxes, screenshot macro).
Screenshots are in `img/`. They were taken from the development stack with
legacy data and the small Eunomia sample vocabulary.

## Build

Needs a TeX Live / MacTeX install with `pdflatex`. Run twice so the table of
contents and cross-references are filled in:

```bash
cd modern/docs/guides
for f in admin-guide user-guide; do
  pdflatex -interaction=nonstopmode $f.tex && pdflatex -interaction=nonstopmode $f.tex
  mv $f.pdf ../COMET-${f}.pdf
done
rm -f *.aux *.log *.out *.toc
```
