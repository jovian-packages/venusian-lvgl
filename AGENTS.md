# Agent guidance — jovian/venusian-lvgl

1. **Read [`.okf/index.md`](.okf/index.md) first.** Open only the concepts the change touches.
2. **The contracts are Topside's** (`Surface\Contracts\Engines`, `Surface\Contracts\Graphics`, `Surface\Engines`). Ask before assuming a change to one.
3. **LVGL's answer, not another library's.** Every pixel is what LVGL makes of the call. Nothing here is made to match another engine, and no test compares against one. What LVGL lacks is left out and reported, never imitated.
4. **Dependencies:** venusian/topside and ext-lvgl; venusian/framework for tests. Never another extension or jovian package, not even in tests; test memory is a draw buffer LVGL allocates. No FFI.
5. **No bulk work in PHP.** A path goes to LVGL in one `lv_vector_path_append_segments()` call from its memory; no loop over points, segments or pixels, and no pixel is a PHP value outside the tests' single-pixel reads.
6. **One route.** Vectors are drawn into the frame's 32-bit source and composited by LVGL's image blend in the frame's format; nothing draws vectors straight into a display. Every LVGL call that answers is checked. The evidence is in [`.okf/design/driver.md`](.okf/design/driver.md).
7. **Tests** hold what the driver wrote: each value it maps onto LVGL's, each capability both ways, each format, a frame's life, a frame on a surface that lends its memory, an unchanged picture not built again. They take the recorder the application gives. Pixels are read one at a time at points well inside and well outside a shape, through LVGL with the memory's true format, every expected value written in the test as LVGL gives it. Run them as [`.okf/runbooks/testing.md`](.okf/runbooks/testing.md) says: in a workbench, never the repo root.
8. **Leave nothing behind.** No `vendor/`, lock file, `composer.dev.json` or scratch file stays in the repo after a run; `.gitignore` hiding it does not make it gone.
9. **House files travel with the code.** A change that alters behavior updates `README.md`, the `.okf` concept it touches (bump `generated.at`), `.okf/log.md`, and `SECURITY.md` when what the package reads or writes changes. `.github/workflows/tests.yml` runs the suite on GitHub.
10. **Version** 0.11.0, the framework's line.
