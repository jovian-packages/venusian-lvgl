---
type: Module
title: Engine
description: The lvgl engine as built - its pieces, what a frame holds, what each request does, and what drawing measured through execute(), with the group buffer decided by it.
resource: src/Engine/
tags: [lvgl, engines]
status: draft
generated: { by: claude-opus/5.5, at: 2026-12-08T04:27:26Z }
sources:
  - id: engine
    resource: src/Engine/
    title: LVGLEngine, LVGLFrame, LVGLWalker, LVGLNode, LVGLCompiler, LVGLPicture, LVGLItem, LVGLPaint, LVGLImage, LVGLBuffer, LVGLFormat, LVGLPages
  - id: design
    resource: ../design/driver.md
    title: The lvgl driver, the design with its evidence
---

# Pieces

| Class | What it is |
|---|---|
| `LVGLEngine` | extends topside's `RenderingEngineAdapter` and implements `GlyphEngine` and `ImageEngine`; registered as `lvgl` on topside's `EngineManager`; checks ext-lvgl for what it calls when it is made and starts LVGL if it is not; states its formats, each with LVGL's color format and whether it is drawn into lent memory; makes a frame in the `PixelMemory` a surface lends, else, whether it lends nothing or only other forms, a frame of its own in the first of its `formats()` that `makes()` names, else the first of `makes()`; keeps none of the frames; keeps each compiled picture for as long as the picture lives[^engine] |
| `LVGLFrame` | one frame's memory, the display on it, its 32-bit source and the canvas that draws into the source; held weakly by the callables LVGL keeps, and released when dropped |
| `LVGLWalker` | topside's `SceneReader`: one request's walk into nodes, and each picture's place in paint order |
| `LVGLNode` | a group or a picture in a walk: the transform to the frame's pixels, a group's opacity, the box |
| `LVGLCompiler` | topside's `PictureReader`, `GlyphReader` and `ImageReader`: one picture into `LVGLItem`s, `LVGLImage`s and `LVGLMask`s, each vector path made in one call from the outline's memory |
| `LVGLPicture` | the items (`LVGLItem`, `LVGLImage` and `LVGLMask`) and what the picture missed; frees its vector paths with it |
| `LVGLItem`, `LVGLPaint`, `LVGLMask` | a vector fill or stroke with its settings and paint, or a mask-only glyph run keeping its `LV_COLOR_FORMAT_A8` `lv_draw_buf_t` headers by frame scale and drawn via `lv_draw_image()` with `recolor` |
| `LVGLImage` | an image: a header over its pixels, and a rectangle of its size that LVGL fills with them |
| `LVGLBuffer` | an owner that destroys an LVGL draw buffer when its last reference goes; a frame's own memory is held through one |
| `LVGLFormat` | one format the engine states: the spec, LVGL's color format, whether it is drawn into lent memory, and for vertical pages their bit order |
| `LVGLPages` | a frame's vertical pages in memory from LVGL's allocator, freed when its last reference goes; makes each page from its 8-row band of the I1 frame with `lv_draw_i1_convert_to_vtiled()` |

# What a frame holds

The frame's memory (its own, or lent), a display in DIRECT mode on that memory with a black bottom layer, one object the frame's size whose draw callback composites the source, the source (`ARGB8888`, the frame's size, LVGL's heap) with a second header that declares it premultiplied, a canvas that is a never-loaded screen of the display, the record of whether the last request drawn into this memory was a finished draw through the display, and for that draw the places it drew, the list objects it drew (held weakly, in order, each with its `DrawList::revision()`) and what it missed. Why each is so, with LVGL's lines and the probes, is the design page.[^design]

# Requests

| `$holds` | The source | The frame's memory | `changed` |
|---|---|---|---|
| `NOTHING` | drawn whole | the whole screen refreshed | the whole frame |
| `LAST_DRAW`, the record set, the same list objects in the same order, each at the revision it had | nothing: no walk, no compare, no call into LVGL | nothing | none; `missed` is what that draw missed |
| `LAST_DRAW`, the record set, no more than `LV_INV_BUF_SIZE` boxes changed | redrawn in each merged area only | those areas refreshed | the areas LVGL flushed; none when nothing changed |
| `LAST_DRAW`, the record not set, or more boxes than that | drawn whole | the whole screen refreshed | the whole frame |
| `BACKDROP` | drawn whole | composited through a canvas layer over the memory, nothing cleared | the whole frame |

# Glyphs

`LVGLEngine` implements `GlyphEngine` (`RUNS` and `MASKS` true) and `LVGLCompiler` implements `GlyphReader`. Outline runs (TrueType quadratics and CFF cubics) compile once to `LVGLItem` paths via `lv_vector_path_append_segments()` with full solid and gradient paint support (subject to `LV_GRADIENT_MAX_STOPS`). Mask-only runs (bitmap faces) painted with a solid color compile to `LVGLMask`, which requests `MaskDepth::ONE_BYTE` and initializes its `LV_COLOR_FORMAT_A8` `lv_draw_buf_t` header once per frame scale (`LVGLMask::buffer()`) and keeps both on the compiled picture for subsequent frames. Each frame draws the kept buffer in exact paint order inside `drawNodes()` by flushing any open vector descriptor and calling `lv_draw_image()` onto the premultiplied header (`$premultiplied`) with `recolor` and `opa`, snapping upright translations to whole device pixels and supporting orthogonal rotation/scale via `rotation`/`scale_x`/`scale_y` (using `LV_SCALE_NONE` bound by `ext-lvgl`). Because `ext-lvgl`'s `lv_draw_image_dsc_t` has no `bitmap_mask_src` and cannot represent skew or reflection, a mask-only run painted with a gradient (proposal 25) or transformed with skew/reflection is left out and reported under `GlyphCapability::MASKS`.

# Images

The compiler asks an image, or its part, for `FormatSpec::bgra8Premultiplied()` once, and makes an `LVGLImage`: an `ARGB8888` header over the pixels where they lie, flagged `LV_IMAGE_FLAGS_PREMULTIPLIED`, and a rectangle path of its size. The image is added to the open vector descriptor as any fill is, with `lv_draw_vector_dsc_set_fill_image()`, so it keeps its place in the paint order. The fill takes no color format but `ARGB8888` (`lv_draw_sw_vector.c` 304), and the flag keeps the decoder from multiplying the pixels again (`lv_image_decoder.c` 355-361). Rows that are not packed are packed in the image's own memory (`lv_draw_sw_vector.c` 310-321), so such pixels are not handed over. ThorVG copies the pixels for the draw (324).

`lv_draw_image()` is not the route. It bounds a transformed image by the transform of its last pixel's first corner (`lv_draw_image.c` 336-361), so a scaled image is cut short, and it draws no mirror or shear. Probed:

| Image | `lv_draw_image()` | `lv_draw_vector_dsc_set_fill_image()` |
|---|---|---|
| 10 × 10 at 2 | 19 pixels wide | 20 |
| 2 × 2 at 20 | 21 | 40 |
| 1 × 1 at 20 | 1 | 20 |

A descriptor's fill stays what it was set to, and a gradient or an image is painted whatever the fill's opacity (`lv_draw_sw_vector.c` 336-361). So a stroke sets a solid fill before it sets the fill's opacity to 0.

| `ImageCapability` | Case | Evidence |
|---|---|---|
| `IMAGES` | has the call | an image whose pixels come back null, in rows that are not packed, or at an address that is not 4-byte aligned is left out and named by this one; one whose pixels are refused with an `ImageException` is left out and reported through the adapter's `report()`, once when its picture is compiled, and nothing is missed |
| `TRANSFORMS` | has the call | the fill takes the path's whole matrix (`lv_draw_sw_vector.c` 329-331) |
| `SAMPLING` | lacks it | the fill has one way; the image is drawn that way whatever is asked, and nothing is missed |
| `SIZE` | lacks it | an image header keeps a row's bytes, and its rows, in 16 bits (`lv_image_dsc.h` 101): at most 16,383 pixels wide and 65,535 tall. Such an image is left out; a part of it that fits is drawn |

A 1920 × 1080 frame of the engine's own, drawn as `NOTHING`, best of seven, PHP 8.4 ZTS, macOS arm64: empty 1.01 ms; a 1920 × 1080 image at its size 2.32 ms; the same image at half its size 5.71 ms.

# Measured

Measured on commit 849bdcc (the same-list rows on the commit that adds the shortcut), with topside d688641 and ext-lvgl 6f5d365. PHP 8.4.27 ZTS with `pcov.enabled=0`, macOS arm64. A 1024 × 768 frame of the engine's own (RGB565); N fills, one picture each, an 8 × 6 rectangle of five segments, the last inside a group of its own; one list from the recorder the application gives. Each row is the best of seven runs, a new frame each run, `execute()` called directly.

| Request | 500 fills | 10,000 fills |
|---|---|---|
| `NOTHING`, first draw (every picture compiled) | 3.35 ms | 62.88 ms |
| `NOTHING`, one picture removed and a new one added | 3.23 ms | 64.70 ms |
| `LAST_DRAW`, nothing changed (no area) | 1.45 ms | 35.13 ms |
| `LAST_DRAW`, the last picture's group moved by (3, 2) | 1.60 ms | 41.03 ms |
| `BACKDROP` | 3.09 ms | 64.14 ms |
| `LAST_DRAW`, all 10,000 moved (drawn whole: more boxes than a display holds) | | 102.54 ms |
| the same request as `NOTHING` | | 103.22 ms |

At 10,000 fills, a `LAST_DRAW` with nothing changed through a new `DrawList` of the same tree draws nothing and refreshes nothing; its 35 ms is PHP: the walk, 26.9 ms, and the comparison of places, 16.4 ms, measured apart.

**The same list again.** A list's `revision()` changes whenever anything in its tree changes, so the same list objects at the same revisions are answered with no walk. `LAST_DRAW` with nothing changed, the same `DrawList` object both times, best of seven: 500 fills 1.418 ms without the shortcut, 0.003 ms with it; 10,000 fills 36.947 ms without, 0.008 ms with. No test can tell the two apart, since the walk finds no change either way: the pixels and the response are the same, and these timings are the evidence.

**More areas than a display holds.** 10,000 pictures all moved: 102.54 ms as `LAST_DRAW`, drawn whole because its boxes pass `LV_INV_BUF_SIZE`, beside 103.22 ms as `NOTHING`. Without the limit that request never returned; with it, the comparison stops at 33 boxes.

**A group's buffer.** One 50% group of 100 fills: `NOTHING` 1.45 ms; `LAST_DRAW` with one picture in it moved, 0.53 ms. The buffer is made for each draw at the group's box cut to the area, so a small change already costs a small buffer; a buffer kept from request to request would hold only what the source holds too. Keeping one is not built.

The route's own costs, measured in the design phase at 320 × 480 (the source draw apart from the composite), are on the design page.[^design]

[^engine]: src/Engine/
[^design]: The lvgl driver, the design with its evidence
