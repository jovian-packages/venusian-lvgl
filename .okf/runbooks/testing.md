---
type: Runbook
title: Testing
description: Pixels read one at a time at points well inside and outside each shape, through LVGL with the memory's true format; each format, each capability both ways, a frame's life; lists from the recorder the application gives; a workbench with path repositories to topside and the framework; zhp and CI.
resource: tests/
tags: [lvgl, pest]
status: draft
generated: { by: claude-opus/5.5, at: 2026-12-01T20:00:00Z }
sources:
  - id: pest
    resource: tests/Pest.php
    title: tests/Pest.php
  - id: support
    resource: tests/Support/
    title: tests/Support
  - id: ci
    resource: .github/workflows/tests.yml
    title: tests.yml
---

# Steps

* The suite needs ext-lvgl and stops loudly without it; it checks for no other extension. Each test gets a framework core with topside's providers and this package's, reaches the engine through topside's engine manager, and reads lists from the recorder the application gives.[^pest]
* A pixel is checked at a point well inside or well outside a shape, read from the memory the frame's `PixelMemory` hands over, one pixel a call, with the truth told to LVGL: a draw buffer in the memory's own format (the frame's own buffer, whose 1-bit palette is in it, or a header over lent memory) drawn with `lv_draw_image` onto a cleared 1 × 1 `ARGB8888` canvas placed so the pixel lands on it, and that one pixel read with `lv_canvas_get_px` (`pixelAt()` in `tests/Support`). LVGL widens every format to 8 bits a channel on the way, and a premultiplied pixel comes back straight. Every expected value is written in the test as LVGL gives it: ThorVG 0.15.3 writes an opaque pixel as 254 in the 32-bit formats. When topside's muxer is built, its `pixel()` replaces this reader, and nothing else changes.[^support]
* Vertical pages have no LVGL format, so `pixelAt()` refuses a page buffer: their tests assert what the frame states, and pixels are read through topside's muxer once its manager is built.
* A frame on a surface that lends its memory is checked in a draw buffer LVGL allocates (`lentMemory()`, `lending()` and `lentFrame()` in `tests/Support`), so the tests make no PHP string of pixels.
* Workbench, never the repo root: copy the package without `vendor/`, `.git` and lock files to `<scratch>/jovian/venusian-lvgl` beside `<scratch>/venusian/topside` (a `git archive` of a committed topside) and a link `<scratch>/venusian/framework`; there add each as a path repository (`composer config repositories.topside '{"type": "path", "url": "../../venusian/topside", "options": {"versions": {"venusian/topside": "0.11.99"}}}'`, and the framework the same way) and run `composer update` under the PHP that loads ext-lvgl (`php84 $(which composer) update`).
* Mac: `php84 -d memory_limit=128M vendor/bin/pest`, then `zhp -d memory_limit=128M -d pcov.enabled=0 vendor/bin/pest`.
* After: delete the workbench. The repo keeps no `vendor/` and no lock file.
* CI: `tests.yml` builds ext-lvgl from `php-io-extensions` (branch `0.11.x`), clones `VenusianPHP/topside` beside the checkout as a path repository, and runs the suite on PHP 8.4 and 8.5, Ubuntu 24.04.[^ci]
* A test names the behavior it protects. Break that logic once before trusting the test.

[^pest]: tests/Pest.php
[^support]: tests/Support
[^ci]: tests.yml
