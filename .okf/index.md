---
okf_version: "0.2"
---

# jovian/venusian-lvgl

* [Engine](architecture/engine.md) - The lvgl engine as built: its pieces, what a frame holds, what each request does, and what drawing measured through execute(), with the group buffer decided by it.
* [The lvgl driver](design/driver.md) - The design, approved: the one route through a 32-bit source and LVGL's image blend, the formats it states with their evidence, a frame and its display, the requests, finding what changed, region redraws, compiling a picture, group buffers, what LVGL cannot draw, release, how the suite reads a pixel, threads, and what was measured.

# Runbooks

* [Testing](runbooks/testing.md) - Pixels read one at a time through LVGL with the memory's true format; each format, each capability both ways, a frame's life; a workbench with path repositories to topside and the framework; zhp and CI.
