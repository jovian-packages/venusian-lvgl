---
type: Design
title: The lvgl driver
description: The design of jovian/venusian-lvgl, approved - LVGL 9.6.0 as a drawing driver; the one route through a 32-bit source and LVGL's image blend, the formats it states with their evidence, a frame and its display, the requests, finding what changed, region redraws, compiling a picture, group buffers, what LVGL cannot draw, release, how the suite reads a pixel, threads, and what was measured.
tags: [lvgl, engines, design]
status: approved
generated: { by: claude-opus/5.5, at: 2026-12-01T20:00:00Z }
sources:
  - id: engines
    resource: https://github.com/VenusianPHP/topside/blob/0.11.x/.okf/design/engines.md
    title: topside's Engines design
  - id: ext
    resource: https://github.com/php-io-extensions/lvgl/tree/0.11.x
    title: ext-lvgl, which binds LVGL 9.6.0 and compiles it in
---

# jovian/venusian-lvgl

A drawing driver in `Surface\Engines` that draws a `DrawList` with LVGL 9.6.0 through ext-lvgl, into memory a surface lends or memory of its own, in 16-bit, 8-bit gray and 32-bit formats, and 1-bit in memory of its own. Built against topside d688641 and ext-lvgl d87bd66; modeled on jovian/venusian-thor ac39c27. Approved by Angel on 2026-12-01 and built from this page.

## Names and scaffolding

* Package `jovian/venusian-lvgl`, namespace `Jovian\Rendering\LVGL\`, provider `Jovian\Rendering\LVGL\Providers\VenusianLvglServiceProvider`, driver name `lvgl`.
* `src/Engine/`: `LVGLEngine` (extends `RenderingEngineAdapter`), `LVGLFrame` (`Frame`), `LVGLWalker` (`SceneReader`), `LVGLCompiler` (`PictureReader`), `LVGLPicture` with its `LVGLItem`s (a fill or a stroke and its settings) and their `LVGLPaint`s, as pluto holds a step in a class of its own, `LVGLNode`, as thor has `ThorVGNode`, and `LVGLBuffer`, an owner that destroys an LVGL draw buffer when its last reference goes.
* README, SECURITY, LICENSE, AGENTS, CLAUDE, `.github/workflows/tests.yml`, `phpunit.xml`, `.okf/` (index, log, `architecture/engine.md`, `runbooks/testing.md`) copied from venusian-thor and adapted. `composer.json` requires `ext-lvgl` and `venusian/topside`; no other library's extension. Config follows the built drivers: venusian-thor and venusian-blend2d each ship a config file because their library takes a thread count (`config/thorvg.php` `threads`, `config/blend2d.php` `thread_count` and `jit`), and venusian-pluto, whose library takes none, ships no config file and its provider merges none. LVGL's software renderer here takes no setting at draw time (it runs on the calling thread: `LV_USE_OS LV_OS_NONE`, ext-lvgl's `lv_conf.h` 19), so venusian-lvgl is pluto's case: no `config/` directory.
* Nothing names a recorder, ext-drawlist or an application. No FFI. No `final` without a reason. No pixel bytes in PHP and no loop over pixels; no path appended segment by segment from PHP.

## The route: one for every format

LVGL's `lv_draw_vector()` is correct only on a 32-bit layer. On any other layer ThorVG draws into a temporary premultiplied buffer that `_blend_draw_buf()` blends back as straight, into RGB565, RGB565A8 and RGB888 only (`lib/lvgl/src/draw/sw/lv_draw_sw_vector.c` 396-427, 500-509). Measured: half-opaque red over black is `0x3800` in RGB565, and RGB565_SWAPPED, L8, I1 and ARGB8888_PREMULTIPLIED stay zero. Recorded in ext-lvgl's README as LVGL's fault.

The driver draws every format the same way:

1. **The source.** A list's paths are drawn with `lv_draw_vector()` on a canvas layer over a 32-bit buffer of the driver's own, declared `ARGB8888`. ThorVG writes there directly, premultiplied, and LVGL's shortcut never runs.
2. **Declared premultiplied.** A second draw buffer header over the same memory, `lv_draw_buf_init(..., LV_COLOR_FORMAT_ARGB8888_PREMULTIPLIED, stride, address, stride × h)`. The software image blend reads the header's color format (`lv_draw_sw_img.c` 226, set at 273, 281, 329, 426). It never reads `LV_IMAGE_FLAGS_PREMULTIPLIED`, whose readers are the decoders, `lv_draw_buf.c` 514/530, vg_lite and nanovg.
3. **Composited.** In the frame's display, one `lv_obj` sized to the frame, whose `LV_EVENT_DRAW_MAIN` callback calls `lv_draw_image()` with that header as `src`, once. LVGL clips it to the invalidated areas and blends it in the display's own format through its general blend (`lv_draw_sw_blend.c` 240-286).

No special case draws vectors straight into a 32-bit display: that would be LVGL's mislabeling turned around. The known cost of that choice, measured at 320 × 480: `lv_draw_vector` straight into an ARGB8888 display, 40 µs whole and 10 µs for a 64 × 96 region, against 31 µs for the source plus 274 µs for the composite into ARGB8888.

PHP runs once for each picture and each area, never for a pixel.

## Formats

Each spelled with `FormatSpec`'s constructor at topside efbe78a. Every one was built without an exception:

| LVGL | FormatSpec | `describe()` |
|---|---|---|
| `RGB565` | `new FormatSpec(ROW_MAJOR, B16, endianness: Endianness::LSB)` | 16-bit rows, low byte first |
| `RGB565_SWAPPED` | `new FormatSpec(ROW_MAJOR, B16, endianness: Endianness::MSB)` | 16-bit rows, high byte first |
| `L8` | `new FormatSpec(ROW_MAJOR, B8)` | 8-bit rows of gray levels |
| `ARGB8888` | `FormatSpec::bgra8Straight()` | 32-bit rows, BGRA, straight alpha |
| `ARGB8888_PREMULTIPLIED` | `FormatSpec::bgra8Premultiplied()` | 32-bit rows, BGRA, premultiplied alpha |
| `I1` | `new FormatSpec(MONO_HORIZONTAL, B1)` | 1-bit rows, high bit first |
| `I1`, then pages | `new FormatSpec(MONO_VERTICAL_PAGE, B1)` | vertical pages, low bit first |
| `I1`, then pages | `new FormatSpec(MONO_VERTICAL_PAGE, B1, bit_order: BitOrder::MSB_FIRST)` | vertical pages, high bit first |

* `draws()` and `makes()`: RGB565, RGB565_SWAPPED, L8, bgra8Straight, bgra8Premultiplied, in that order.
* `makes()` also: I1, then vertical pages low bit first and high bit first, last.
* XRGB8888, I2, I4: nowhere.

**Order.** RGB565 first because it is LVGL's 16-bit format: `LV_COLOR_DEPTH 16` is `LV_COLOR_FORMAT_RGB565` (`lv_conf_internal.h` 171-172). The others follow by what each costs LVGL, measured as the composite of a 320 × 480 frame: RGB565 170 µs, RGB565_SWAPPED 205, L8 252, ARGB8888 274, ARGB8888_PREMULTIPLIED 332.

**I1, in `makes()` only.** LVGL's I1 display and draw buffers carry an 8-byte palette before the pixels; lent memory has none, and a draw buffer over lent I1 memory wants the same 8 bytes. A frame of 1-bit memory is LVGL's own I1 draw buffer, header included, made on a surface that lends nothing and wants 1-bit rows: on such a surface `frame()` makes the first format `DrawingSurface::formats()` wants that `makes()` names, or the first of `makes()` when it wants none of them, and never refuses for a format (topside d688641). Its `PixelMemory` states the address of the first pixel, 8 bytes in, with the buffer as owner, and the stride LVGL uses: `ceil(w / 8)` bytes, no padding (measured: 1, 1, 1, 2, 2, 3, 32 bytes for widths 1, 7, 8, 9, 10, 17, 250). Bits are high first (`lv_draw_sw_blend_to_i1.c` 261), set by luminance.

**Strides.** LVGL pads no rows: RGB565 is `2w`, L8 is `w`, 32-bit is `4w`. Lent memory is refused in `frame()` unless its stride is at least that, with the sizes named, as thor refuses.

**Vertical pages, in `makes()` only.** Added for the SSD1306 panel (128 × 64): a byte is a column of 8 rows, low bit the top row for low bit first; `width` bytes a page, a page a band of 8 rows; byte offset `(y >> 3) * width + x`. LVGL has no color format for it. `lv_draw_i1_convert_to_vtiled()` (`lv_draw_utils.c` 234-262) writes bit `x * height + y`: over a whole frame that is column after column, not pages, but over one band of height 8 it is bit `x * 8 + y`, byte `x`, bit `y`, one page. So the frame draws into its own I1 frame as for 1-bit rows and makes each page with one call over its band: `buf` the first pixel plus `page * 8 * stride`, `buf_size` `stride * 8`, height 8, `out_buf` the page buffer plus `page * width`, `out_buf_size` `width`. Each call is handed its own page only, because LVGL clears its `out_buf` first (`lv_draw_utils.c` 245). LVGL takes a width and a height that are multiples of 8 (`lv_draw_utils.c` 240). A width that is not is refused by `frame()`, naming that rule. For a height that is not, the I1 rows are grown to the next multiple of 8 and zeroed, the display is given the frame's height, and the rows past it stay zero, so the last page's high bits are zero. Each format entry is an `LVGLFormat`: the spec, LVGL's color format, whether LVGL draws it into lent memory, and for pages their bit order.

The page buffer is `ceil(height / 8) * width` bytes from LVGL's own allocator, `lv_malloc_zeroed()` (ext-lvgl f68344e), owned by an `LVGLPages` that calls `lv_free()` when the last reference goes. LVGL is built on the C library's allocator (`LV_STDLIB_CLIB`), where `lv_free()` is `free()`, so the pages may outlive `lv_deinit()`. The frame's `PixelMemory` is the page buffer: its first byte, stride `width`, the wanted format; the I1 frame stays inside the frame. After each draw only the pages the flushed areas touch are made, all of them on a whole draw; the loop in PHP is over pages. `$changed` keeps x and width as LVGL flushed them (whole bytes, as for I1) and grows y and height to whole pages, inside the frame. The same-lists shortcut answers `[]` and makes no page.

Probe, ext-lvgl 1905e83, zhp, pcov off: a 128 × 64 I1 frame of 21 known pixels, made page by page, equals the page bytes worked out by hand, low bit first and high bit first. Converting only pages 3 and 4 after a change in them equals converting all 8. At 128 × 60 on 64 rows filled white, the display flushes `0,0-127,59` only and page 7 reads `f0` (rows 60-63 untouched). A 4-row band is refused by LVGL, which writes nothing. All 8 pages 8.7-9.4 µs, one page 1.14-1.18 µs.

**Alignment.** `lv_display_set_buffers_with_stride` refuses a buffer that is not where `lv_draw_buf_align` puts it (`lv_display.c` 551-555), and does nothing else. `lv_draw_buf_align` rounds an address up to `LV_DRAW_BUF_ALIGN` and ignores the color format (`lv_draw_buf.c` 691-699). ext-lvgl leaves it at LVGL's default, 4 (`lv_conf_internal.h` 406-412). So LVGL asks for an address that is a multiple of 4 in every format, RGB565, RGB565_SWAPPED, L8, both 32-bit formats and I1 alike. `frame()` refuses lent memory at an address of 0 or one that is not a multiple of 4, naming the address and the rule, before LVGL is handed it. The header the canvas route puts over lent memory (`lv_draw_buf_init`) is at the same address, so the same check covers it. A region view inside the source is at `lv_draw_buf_goto_xy` of a 32-bit buffer, a multiple of 4 by construction.

**On an ink panel**, a muxed frame lands on paper white and a frame drawn directly lands on zero.

## Pixel values

Measured through the route, read back well inside each shape: white rect, 50% red rect. "Over black" is a display draw with the bottom layer black; "over gray" is the canvas route over an opaque gray backdrop.

| Format | 50% red over black | 50% red over opaque mid gray |
|---|---|---|
| RGB565 | `0x7800` (red 15 of 31) | `0xBA08`, exact |
| RGB565_SWAPPED | bytes `78 00` | bytes `ba 08`, exact |
| L8 | 37 (38 expected) | 101 (102 expected) |
| I1 | bit 0 (luminance about 38) | white sets bits, as expected |
| ARGB8888 | `00 00 fe 7f`, straight | `40 40 bf ff`, exact |
| ARGB8888_PREMULTIPLIED | `00 00 7f 7f` | `3f 3f be ff` |

ThorVG 0.15.3 writes an opaque white as 254 (`fe fe fe fe`), and that alpha is carried over an opaque backdrop. These values are LVGL's own answers and are not corrected. The suite's expected values are written as LVGL gives them, at points well inside a shape. The README says that a pixel ThorVG 0.15.3 calls opaque is 254.

## A frame

* **Display.** One `lv_display_t` for each frame on the frame's memory: `lv_display_set_color_format`, `lv_display_set_buffers_with_stride(..., LV_DISPLAY_RENDER_MODE_DIRECT)`, so untouched pixels stay. Its flush callable records each area and calls `lv_display_flush_ready`; it sends nothing anywhere. No timer: a draw is one `lv_refr_now($display)` inside `execute()` (`lv_refr.c` 88).
* **Bottom layer.** For a format without alpha LVGL makes the bottom layer opaque (`lv_display.c` 165-170) in the default white (`lv_style.c` 435-437). The frame sets it black with `lv_obj_set_style_bg_color(lv_display_get_layer_bottom($d), black, 0)`, bound in ext-lvgl e110b03.
* **Source.** One `ARGB8888` buffer the size of the frame, made with `lv_draw_buf_create` (LVGL's heap, outside PHP's `memory_limit`). The frame owns it and frees it with `lv_draw_buf_destroy` in `release()`. 320 × 480 is 614,400 bytes, stride 1280.
* **Own memory** (`makes()`): `lv_draw_buf_create` in the first format `makes()` answers, zeroed; its `PixelMemory` holds an owner that destroys the buffer when the last reference to it goes. It is handed to the display by address, as lent memory is (`lv_display_set_buffers_with_stride`; a 1-bit buffer from its palette, 8 bytes before the first pixel): ext-lvgl lets go of a buffer handed with `lv_display_set_draw_buffers` when the display goes, and the frame's own memory outlives its display.
* **Lent memory**: refused in `frame()` before LVGL is handed it, when its size differs from the surface's, its format is not in `draws()`, or its stride is shorter than LVGL's for the width, or its address is 0 or not a multiple of 4.
* **Lifetime.** A frame lives within one PHP request, because ext-lvgl ends LVGL (`lv_deinit()`) at request shutdown. For an application, that request is its whole run.

## Requests

| `$holds` | What the driver does | `changed` |
|---|---|---|
| `NOTHING` | source redrawn whole; whole screen invalidated; `lv_refr_now` | the whole frame |
| `LAST_DRAW`, the record set | changed pictures found (below); source redrawn only in their areas; those areas invalidated; `lv_refr_now` | the areas the flush callable was handed |
| `LAST_DRAW`, the record not set | as `NOTHING` | the whole frame |
| `BACKDROP` | source redrawn whole; composited through a canvas layer over the frame's memory, not the display | the whole frame |

* **NOTHING reaches zero.** With the bottom layer black, undrawn bytes after a whole redraw are zero in all six formats: 224, 224, 112, 12, 448 and 448 bytes measured. In I1 and both 32-bit formats LVGL clears each redrawn area itself, because LVGL counts I1 as having alpha (`lv_color.c` 98, `lv_refr.c` 1066-1069).
* **BACKDROP through the canvas route.** Inside an invalidated area the display never keeps what the memory held. It clears the area for a format with alpha (`lv_refr.c` 1066-1069) and paints the opaque bottom layer for one without (`lv_display.c` 165-170). So a BACKDROP request draws the premultiplied source with `lv_draw_image` on `lv_canvas_init_layer` over a draw buffer header in the frame's format at the frame's memory, then `lv_canvas_finish_layer`. Measured over an opaque gray backdrop: every undrawn byte kept, in all six formats. In I1 the header over lent memory wants the palette, so BACKDROP in I1 is drawn only into the frame's own I1 memory, which has it.
* **The record**, exactly as `ThorVGFrame`'s: cleared at the start of every request and set only when a display draw finishes. A BACKDROP draw, or a throw, leaves it unset, so a LAST_DRAW after a BACKDROP draws whole.
* **`$changed`** is the areas the flush callable was handed. For I1, LVGL widens an area to whole bytes (measured: `(1,1)-(13,7)` flushed as `(0,1)-(15,7)`), and `$changed` reports the widened area, since those are the bytes LVGL wrote. Outside the invalidated area no byte changed in any format.
* **Only the invalidated area is written**: measured in all six formats, 0 bytes changed outside it.

## Finding what changed

LVGL does not compare scenes: it redraws what was invalidated. The driver compares.

* `LVGLWalker` walks the lists against the frame's kept nodes, by object and occurrence, as `ThorVGWalker` does. A node remembers its group's transform, opacity and clip, its picture, and the box it was last drawn in.
* **The scale.** `DrawingSurface::scale()` is how many pixels one drawing unit covers. It enters once, as the root transform, as thor's scene root carries it (`ThorVGFrame::root()`): every path is drawn under `scale × group transforms × the picture's own transforms`, set with `lv_draw_vector_dsc_set_transform`. Every box below is in pixels, after the scale.
* A picture's box is `Picture::bounds()` (its outlines, strokes grown by their reach), through the group transforms above it and the scale: four corners, once for each picture, in PHP, then rounded out to whole pixels and cut to the frame.
* **Appeared, left, moved.** For each picture that appeared or left, its box is an area; for each whose picture object, transform, group opacities or box changed, its old and new boxes are. A place holds its picture weakly, so a new picture recorded in the place of one freed is a change. A group's opacity or transform change marks the boxes of all it holds.
* **A change of order.** Two overlapping pictures that swap places, or a picture that moves up or down among its siblings, changes the frame with no picture appearing, leaving or moving. Each picture drawn has a place (its list, each group above it and itself, each by object and occurrence), and the walk lists the places in paint order. Of the places in both walks, those in the longest run still in the same order stay; each other moved, and its old and new boxes are areas. A pixel whose stack changed lies where a moved picture overlaps one it crossed, so inside the moved picture's own box: adding the crossed pictures' boxes as well changes no pixel, which a break of the code showed (every order test still passed without them), and they are not added. A picture moved into another group or list has another place, so it left one and appeared in another, and its old and new boxes are areas.
* **The same lists.** A list says when anything in its tree changes (`DrawList::revision()`, topside `DrawList.php` 39-40). The frame remembers, for its last finished draw through the display, the list objects it drew (weakly, in order), each one's revision, and what was missed. A trusted `LAST_DRAW` with the same objects in the same order at the same revisions changes nothing: no region, the remembered `missed`, no walk, no compare and no call into LVGL. Any difference goes on to the comparison. `DrawList::changed()` is not used: it answers against the last time that list was asked by anyone, not against what this frame drew.
* **More areas than a display holds.** A display holds `LV_INV_BUF_SIZE` invalid areas (32; ext-lvgl 6f5d365 states it), and one more makes LVGL refresh the whole screen (`lv_refr.c` 339-341), so past it nothing is partial. The comparison stops collecting once it has more boxes than that, and the request is drawn whole: the whole source, the whole screen, the whole frame changed. Below it the boxes are merged where they overlap or touch, at most 32 of them. Measured: 10,000 pictures all moved, 102.5 ms as `LAST_DRAW` beside 103.2 ms as `NOTHING`. No pixel test tells the two ways apart, because LVGL's own count makes a whole refresh past 32 areas either way; the limit is what keeps the comparison and the source from doing region work for nothing.
* **A box that cannot be known.** `bounds()` answers null only for a picture that draws nothing, which adds no area. A picture under a clip that is left out adds its box like any other. No case falls back to the whole frame except the record not being set.

## Redrawing the source in a region

The source is redrawn only where pictures changed, so a small change costs a small source draw and a small composite.

* For each area: a draw buffer header in `ARGB8888` over the area's first pixel of the source (`lv_draw_buf_goto_xy`), the area's width and height, the source's stride, and a declared size of `stride × h`, checked against LVGL's own minimum (`lv_draw_buf.c` 249-252). When the area reaches the source's last row, the view starts at column 0, so its declared bytes lie inside the source.
* The area is cleared with `lv_draw_buf_clear($view, $area)`. With no area, that call zeroes `h × stride` bytes from the first pixel (`lv_draw_buf.c` 197-199), which on a view is past its width, so the area is always given.
* A canvas layer on the view (`lv_canvas_init_layer` sizes it to the header, `lv_canvas.c` 390-398), with the vectors translated by `lv_draw_vector_dsc_translate(-x, -y)`. Only pictures whose box meets the area are added.
* Measured: a region redraw after one fill of 200 moved, compared with the moved picture drawn whole: 0 of 614,400 bytes differ.

## Compiling a picture

`LVGLCompiler` replays a picture once, while it lives (a `WeakMap`, as thor keeps).

* Each outline becomes an `lv_vector_path_t` in one call, `lv_vector_path_append_segments($path, $memory->kinds, $memory->segments, $memory->numbers, $memory->count)`, from the outline's `PathMemory` (ext-lvgl f484d52).
* Fill: the path with its fill color or gradient, fill rule, and the transform current in the picture (`lv_draw_vector_dsc_set_transform`); stroke opacity 0.
* Stroke: width, cap, join, miter limit, dashes, color or gradient; fill opacity 0.
* `save()`, `restore()` and `transform()` keep the matrix stack in PHP, once for each call, not for each pixel.
* **Transforms through LVGL's matrix.** ext-lvgl binds the public struct's field, `lv_matrix_t::$m`, nine floats in the struct's order (`lv_matrix.h` 36-37; ext-lvgl 07650b8, e5f9734). LVGL moves a point by `x' = m[0][0]·x + m[0][1]·y + m[0][2]`, `y' = m[1][0]·x + m[1][1]·y + m[1][2]` (`lv_matrix.c`, `lv_matrix_transform_point`), and topside's six numbers say `x' = a·x + c·y + e`, `y' = b·x + d·y + f`, so `a, b, c, d, e, f` is written as `[a, c, e, b, d, f, 0, 0, 1]`. Evidence: ext-lvgl's test moves points through `lv_matrix_transform_point` under a matrix written this way where the affine puts them, for a translate, a scale, a 30° rotation and a skew. Transforms are composed in PHP once for each path and each place it is drawn (six numbers), never for a point.
* Drawing adds each path to one `lv_draw_vector_dsc_t` for the layer (`lv_draw_vector_dsc_add_path`), then `lv_draw_vector` once.

## A group's buffer

A group whose opacity is below 1 is drawn into a buffer of its own, then composited at its opacity (see `GROUP_OPACITY` below).

* **Size**: the group's box in pixels, the union of the boxes of all it holds, cut to the frame. It is not the frame's size.
* **Life**: made with `lv_draw_buf_create` in `ARGB8888` for each draw that reaches the group, and destroyed (`lv_draw_buf_destroy`) once it has been composited. The source keeps the composite, so what a kept buffer held outside a later area would never be read again; stage 3's group measurement decides whether keeping one is worth building.
* **Under LAST_DRAW**: the buffer is the group's box cut to the area being redrawn, and only what meets the area is drawn into it, then composited into the source there.
* **A nested group** below 1 has its own buffer, composited into its parent group's buffer by the same route; the parent's buffer is composited into the source. A group at opacity 1 has no buffer: its children draw into whatever its parent draws into.
* **Measured**, one 50% group of 100 fills (8 × 6 rects, half of them 50% opaque), whose box is 320 × 20 (a 25,600-byte buffer): drawing the group 135 µs and compositing it 32 µs whole; for a 64 × 20 region of it, 44 µs and 10 µs.

## What LVGL cannot draw

By the three cases in engines.md, each cell from a probe or a line of `lib/`:

| Capability | Case | Evidence |
|---|---|---|
| `QUADRATIC_SEGMENTS` | 1, call | `lv_vector_path_quad_to`; LVGL raises it to a cubic for ThorVG (`lv_draw_sw_vector.c` 117-131) |
| `CLIP_TO_PATH` | 3, none | `lv_draw_vector.h` has no clip path; a clip leaves out what is drawn under it until its restore, or the group with that clip, and is reported |
| `GROUP_OPACITY` | 2, the library's way | a group is drawn into a buffer of its own (an `ARGB8888` header, ThorVG), then `lv_draw_image` of its premultiplied header at the group's opacity onto the source through the source's `ARGB8888_PREMULTIPLIED` header. Probed: two overlapping opaque reds in a 50% group read `00 00 7f 7f` alone and overlapped; a 50% blue drawn after it reads `7f 00 3f be` |
| `GRADIENT_SPREAD` | 1, call | `lv_draw_vector_dsc_set_fill_gradient_spread`; pad, repeat and reflect handed to ThorVG (`lv_draw_sw_vector.c` 178-187, 208) |
| `STROKE_DASHES` | 1, call; the offset case 3 | `lv_draw_vector_dsc_set_stroke_dash` takes the pattern, handed to ThorVG at `lv_draw_sw_vector.c` 250 with no offset, and the bundled ThorVG's `tvg_shape_set_stroke_dash` takes none either (`libs/thorvg/thorvg_capi.h` 1426). `supports(STROKE_DASHES)` is true. A stroke whose `dashOffset()` is not 0 is left out, and `STROKE_DASHES` is in `$missed`, as engines.md's row "dashes, or a miter limit the library cannot set: that stroke" has it |
| `STROKE_MITER_LIMIT` | 1, call; a limit not a whole number case 3 | the setter takes a `uint16_t` (`lv_draw_vector.c` 924, `lv_draw_vector_private.h` 77), handed to ThorVG at `lv_draw_sw_vector.c` 244. `supports(STROKE_MITER_LIMIT)` is true. A stroke with a miter join whose limit is not a whole number from 1 to 65535 is left out and `STROKE_MITER_LIMIT` is in `$missed`; it is never rounded, which would turn a miter into a bevel, or back, at some angle. A round or bevel join is drawn whatever the limit, since the limit shapes only a miter |
| `GRADIENT_UNLIMITED_STOPS` | 3, none | LVGL holds `LV_GRADIENT_MAX_STOPS` (16) stops (`lv_draw_vector_private.h` 46) and drops the rest (`lv_draw_vector.c` 833-834); see "How many gradient stops" |
| `GRADIENT_HARD_STOPS` | claimed 1 | true is claimed from the source: ThorVG 0.15.3's color table steps to the later color at two stops at one offset (`libs/thorvg/tvgSwFill.cpp` 170-179). Stage 1's probe decides; if it fails, `supports()` answers false and the fill or stroke painted with such a gradient is left out |

A gradient's stops keep their own place as `frac / 255` (`lv_draw_sw_vector.c` 199) and their own alpha; a gradient fill's opacity is not applied (`lv_draw_sw_vector.c` 336-361), so the driver sets it to 255 only so LVGL does not skip the path (`lv_draw_vector.c` 987).

## Release

ext-lvgl frees nothing when the last PHP reference goes; LVGL frees it, by a delete call or `lv_deinit()` at the end of the request (ext-lvgl README, "Lifetime"). So the frame frees by calls, in this order:

1. The display, with `lv_display_delete`. It deletes its screens and the `lv_obj` holding the draw callback, and ext-lvgl releases the flush and event callables and clears their handles.
2. The source, with `lv_draw_buf_destroy`; the headers over it are the frame's PHP objects and go with it.
3. Each group buffer, with `lv_draw_buf_destroy`, as its node is dropped.
4. A frame in pages' page buffer, by its `LVGLPages`, after the display, as the frame's own memory goes: `release()` drops the frame's reference, and `lv_free()` runs when the last `PixelMemory` given for it goes too.
5. The frame's own memory, by its owner, not by `release()`. A `PixelMemory` already given holds that memory, as thor's given memory holds its canvas. The owner is a small object of the driver's that holds the `lv_draw_buf_t` and calls `lv_draw_buf_destroy` when the last reference to it goes, so the memory lives exactly as long as someone holds a `PixelMemory` for it.

A second `release()` does nothing. A draw, `give()` or `frame()` work on a released frame throws `EngineException('This frame was released.')`, as `ThorVGFrame::kept()` does.

A frame lives within one request: ext-lvgl calls `lv_deinit()` at the end of each request, which frees every LVGL object. That includes a given frame's own memory, so a `PixelMemory` is not held past the request that made it.

## How the suite reads a pixel

One pixel a call, read the way venusian-thor's suite reads, with the truth told to the library. No FFI, no string of pixels, no loop over pixels: a test reads the handful of points it checks, well inside a shape.

* A draw buffer header over the frame's memory in the memory's real format (the frame's own `lv_draw_buf_t`, or `lv_draw_buf_init` over lent memory at the `PixelMemory`'s address and stride) is drawn with `lv_draw_image` onto a 1 x 1 `ARGB8888` canvas, placed so the wanted pixel lands on it (coordinates `(-x, -y)` to `(w-1-x, h-1-y)`). The one pixel is read with `lv_canvas_get_px`, which is raw for `ARGB8888` (`lv_canvas.c` 227-228).
* LVGL's general blend takes each of the driver's formats as a source into ARGB8888 (`lv_draw_sw_blend_to_argb8888.c`). For I1 the header starts at the buffer's own palette, which the frame's own I1 memory has; that is the only I1 memory the driver makes.
* Expected values are what LVGL gives after its own widening to 8 bits, written in the tests.
* Proven once for each format: one pixel at (5, 3) set, its neighbors zero, read at (5, 3), (4, 3) and (6, 3).

| Format | Pixel set | Read (B G R A) | Neighbors |
|---|---|---|---|
| RGB565 | `0xBA08` (R23 G16 B8) | `41 40 bd ff` | `00 00 00 ff` |
| RGB565_SWAPPED | the same, high byte first | `41 40 bd ff` | `00 00 00 ff` |
| L8 | `0x65` | `65 65 65 ff` | `00 00 00 ff` |
| ARGB8888 | `40 40 bf ff` | `40 40 bf ff` | `00 00 00 00` |
| ARGB8888_PREMULTIPLIED | `00 00 7f 7f` | `00 00 fe 7f`, straight after the blend | `00 00 00 00` |
| I1 | bit set, palette 0 black, 1 white | `ff ff ff ff` | `00 00 00 ff` |

Vertical pages have no LVGL format, so no pixel of a page buffer is read through LVGL: handing it to LVGL under any format would state a format that is not its content. Until topside's muxer manager is built (places.md, build step 5), the page tests assert the format stated, the address, the stride, the changed areas grown to pages, the shortcut, the width refusal and release; the page bytes are the probe above.

When topside's muxer is built, its `pixel()` is the reader the places design gives every suite. This helper is replaced by it then, and nothing else changes.

## Threads

* ext-lvgl gives each PHP thread its own `lv_global_t` under ZTS (`LV_ENABLE_GLOBAL_CUSTOM`, `src/global.c`). Each thread has its own displays and frames; NTS keeps one.
* LVGL's bundled ThorVG keeps its engine count, memory pool, scheduler and loaders once for the process, and LVGL has no option for it. ext-lvgl holds one recursive lock across the 18 bound calls that can reach it (listed in its `.okf/architecture/threads.md`), so vector drawing takes turns across threads; measured 9.56 µs a vector refresh without it, 9.57 µs with it.
* Rule for callers: a frame is used only on the thread that made it. The driver keeps no frames in an array of its own.

## Measured

ZTS, `pcov.enabled=0`, macOS arm64, best of 7, µs. ext-lvgl e110b03.

Two rects (one white, one 50% red), 320 × 480, region 64 × 96 (one twenty-fifth):

| | whole | region |
|---|---|---|
| source, vectors into ARGB8888 | 31 | – |
| `lv_draw_vector` straight into an ARGB8888 display (not used) | 40 | 10 |
| composite into RGB565 | 170 | 13 |
| composite into RGB565_SWAPPED | 205 | 15 |
| composite into L8 | 252 | 18 |
| composite into I1 | 885 | 44 |
| composite into ARGB8888 | 274 | 18 |
| composite into ARGB8888_PREMULTIPLIED | 332 | 20 |

Many fills, 8 × 6 rects, half of them 50% opaque, 320 × 480; the source draw apart from the composite (the composite does not depend on the number of fills; it is the table above):

| Fills | source whole | source region, every path added | source region, only paths whose box meets it |
|---|---|---|---|
| 500 | 699 | 655 | 45 |
| 10,000 | 15,044 | 14,640 | 1,490 |

A region costs what its paths cost: ThorVG does not cull paths outside the layer, so the driver adds only the pictures whose box meets the area.

## How many gradient stops

LVGL holds `LV_GRADIENT_MAX_STOPS` stops in a fixed array inside every vector gradient (`lv_draw_vector_private.h` 46), and every path a vector descriptor holds carries a fill gradient and a stroke gradient. ext-lvgl set 8 when LVGL was vendored (fe41d51), not on evidence; LVGL's default is 2. It is now 16 (ext-lvgl 8073d67), the largest value measured with no cost, and ext-lvgl states it as `LV_GRADIENT_MAX_STOPS` (eedb4f6), which the driver reads.

Measured: the source draw of the many-fill picture, ext-lvgl rebuilt at each value, best of 7, and the process's peak resident memory (`/usr/bin/time -l`). 

| `LV_GRADIENT_MAX_STOPS` | 500 fills | peak memory | 10,000 fills | peak memory |
|---|---|---|---|---|
| 2 | 642 µs | 121.0 MB | 14,856 µs | 142.6 MB |
| 8 | 679 µs | 121.9 MB | 15,330 µs | 140.4 MB |
| 16 | 666 µs | 121.9 MB | 15,618 µs | 140.7 MB |
| 64 | 648 µs | 122.5 MB | 16,187 µs | 175.4 MB |
| 256 | 703 µs | 125.6 MB | 18,957 µs | 206.1 MB |

From 2 to 16 the differences are within the differences between runs. From 64 the cost shows and grows with the limit: at 10,000 fills, 35 MB more peak memory at 64 and 66 MB more at 256 than at 8, and 24% more time at 256. The array is in every path's fill and stroke gradient whether the path has a gradient or not, so the cost follows the number of paths, not the number of gradients.

The bundled ThorVG sets no limit on stops: it takes any count and spreads them over a color table of `GRADIENT_STOP_SIZE` entries, 1024 (`libs/thorvg/tvgSwFill.cpp` 35). More than 1024 stops cannot all show. That is the only bound in the library below LVGL's array; nothing in LVGL or ThorVG gives a reason for 8, or for any value between 16 and 1024.

Decided by Angel: topside's `Capability::GRADIENT_UNLIMITED_STOPS` (527d943), a gradient of any number of stops. LVGL answers false to it, draws a gradient within its number, and leaves out the fill or stroke painted with one beyond it, reporting the capability. It never draws the first stops as if they were all.

## Extension work this driver depends on

* `lv_vector_path_append_segments` (f484d52), the per-thread global and ThorVG lock (30f4cb9), `lv_obj_set_style_bg_color` (e110b03), `LV_GRADIENT_MAX_STOPS` at 16 (8073d67) and as a constant (eedb4f6), `lv_matrix_t::$m` (07650b8, e5f9734).

## Stages

1. Scaffolding, the engine, frames on own and lent memory, the route, NOTHING and BACKDROP, the record, the capability table probed (hard stops included), the suite.
2. LAST_DRAW: the walker, boxes, region redraws of the source and of group buffers, `$changed`; the partial-redraw probes as thor's stage 2 ran them, with these added: two overlapping pictures swapped, a picture moved up and down among its siblings, and one moved into another group and into another list, each compared with a whole draw.
3. Measurements at 500 and 10,000 fills through `execute()`, and the `.okf` engine page: [engine](../architecture/engine.md).
