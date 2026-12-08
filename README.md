# jovian/venusian-lvgl

[LVGL](https://lvgl.io) for Venusian Topside, through [ext-lvgl](https://github.com/php-io-extensions/lvgl): the `lvgl` drawing engine. It draws a draw list on the CPU into memory of its own or memory a surface lends it, in 16-bit, 8-bit gray and 32-bit formats, and 1-bit rows and vertical pages in memory of its own: the formats small panels take, with no conversion between the engine and the panel.

## Requirements

- Linux or macOS, PHP 8.4+.
- [ext-lvgl](https://github.com/php-io-extensions/lvgl) 0.11, which builds the LVGL 9.6.0 it ships with, with its `lv_vector_path_append_segments()`, `lv_obj_set_style_bg_color()` and `lv_matrix_t::$m`.
- venusian/topside 0.11.

## Install

```bash
composer require jovian/venusian-lvgl
```

The provider registers `lvgl` on topside's engine manager. Name it in config to make it the default:

```php
// config/engines.php
return ['default' => 'lvgl'];
```

There is nothing to configure: LVGL draws on the calling thread.

## Usage

```php
use Surface\NutsAndBolts\Color;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameRequest;
use Surface\Engines\OffscreenSurface;
use Surface\Contracts\Graphics\Painter;

$recorder = app('graphics.recorders')->driver();
$root = $recorder->group()->add($recorder->record(
    fn (Painter $painter) => $painter->fill(
        $painter->path()->moveTo(10, 10)->lineTo(90, 10)->lineTo(50, 90)->close(),
        new Color(1.0, 0.0, 0.0),
    ),
));

$engine = app('engines')->driver('lvgl');
$frame = $engine->frame(new OffscreenSurface(100, 100));
$engine->execute(new FrameRequest($frame, [$recorder->list($root)]));

$memory = $frame->give(PixelMemory::class);      // address, width, height, stride, 16-bit rows, low byte first
```

## Behavior

- **One route for every format.** LVGL's `lv_draw_vector()` is correct only on a 32-bit layer: on any other, LVGL blends ThorVG's premultiplied output back as straight, and into RGB565 and RGB888 only (`lv_draw_sw_vector.c` 396-427, 500-509; recorded in ext-lvgl's README). So a frame draws a list's paths into a 32-bit buffer of its own, declared `ARGB8888`, where ThorVG writes directly; a second header over the same memory says what it truly holds, `ARGB8888_PREMULTIPLIED`; and LVGL's image blend composites it into the frame's memory in the memory's own format. No pixel passes through PHP.
- **Formats.** `draws()` and `makes()`: 16-bit rows low byte first (LVGL's RGB565), 16-bit rows high byte first (RGB565_SWAPPED), 8-bit gray rows (L8), `FormatSpec::bgra8Straight()` (ARGB8888) and `FormatSpec::bgra8Premultiplied()` (ARGB8888_PREMULTIPLIED), in that order: RGB565 is LVGL's 16-bit format, and the rest follow by what LVGL's composite into each costs. `makes()` also answers 1-bit rows, high bit first (I1): LVGL keeps a palette 8 bytes before an I1 buffer's pixels, which lent memory has not, so 1-bit is drawn only into LVGL's own buffer, and its `PixelMemory` states the first pixel's address and LVGL's stride, `ceil(width / 8)`. LVGL pads no rows. `makes()` also answers vertical pages (an SSD1306's layout: a byte a column of 8 rows, a page a band of 8 rows), low bit first and high bit first: the frame draws into its own I1 frame, rows grown to the next multiple of 8 and zeroed, and after each draw LVGL's `lv_draw_i1_convert_to_vtiled()` makes each page the flushed areas touch from its 8-row band. Its `PixelMemory` is the page buffer, from LVGL's allocator: `ceil(height / 8)` pages of `width` bytes, stride `width`, the rows past the height zero. The width is a multiple of 8, as LVGL's conversion takes it (`lv_draw_utils.c` 240); another width is refused. A surface that lends no `PixelMemory`, whether it lends nothing or only other forms, gets a frame of the engine's own. A frame of its own is in the first format the surface wants (`DrawingSurface::formats()`) that `makes()` names, else the first of `makes()`, zeroed, outside PHP's `memory_limit`, and lives while a `PixelMemory` it gave is held.
- **Lent memory** is drawn into only at the surface's size, in a format `draws()` answers, with rows no shorter than LVGL's for the width, at a non-zero address that is a multiple of 4 (what `lv_draw_buf_align` asks for in every format); any other is refused when the frame is made, naming the rule, before LVGL is handed it.
- **Values.** ThorVG 0.15.3, which LVGL bundles, writes a pixel it calls opaque as 254, and the 32-bit formats keep it; LVGL reads a 16-bit or 8-bit pixel back widened to 8 bits a channel. A gradient stop's place is kept to 1/255.
- **Requests.** `execute()` draws a request's lists in order:
  - `NOTHING`: drawn whole through an LVGL display in DIRECT mode on the frame's memory; what nothing covers is zero in every format (the display's bottom layer, which LVGL paints under a format without alpha, is black); the whole frame changed.
  - `LAST_DRAW`: only the areas a change covers are redrawn, in the frame's source and through the display, and the response's `changed` is the areas LVGL wrote, none when nothing changed (a 1-bit frame's widened to whole bytes, a frame in pages' also grown to whole pages, inside the frame). The same list objects at the same revisions (`DrawList::revision()`) are answered at once, with no walk and nothing drawn. A change is a picture that appeared, left, moved, changed its transform or the opacity of a group above it, or changed its place in the order. It is drawn whole, the whole frame changed, unless the last request drawn into this memory was a finished draw through the display, and when a change covers more areas than a display holds (`LV_INV_BUF_SIZE`, 32), past which LVGL refreshes the whole screen itself.
  - `BACKDROP`: composited through a canvas layer over the frame's memory, which clears nothing and paints no bottom layer: every pixel the lists do not cover keeps what the frame held; the whole frame changed.
  It never reads the request's `$formats`: the memory is in the format it is, and converting it is a middleware's work. It draws only into a frame of its own class.
- **Drawing.** Paths with quadratic and cubic segments, both fill rules, solid colors, linear and radial gradients with every spread and up to `LV_GRADIENT_MAX_STOPS` (16) stops, hard stops, caps, joins, whole-number miter limits, dashes, group opacity, save, restore and transforms are LVGL's own. A path reaches LVGL from its own memory in one call; a transform is written into LVGL's matrix as `[a, c, e, b, d, f, 0, 0, 1]`.
- **Glyph runs.** The engine is a `GlyphEngine`, and answers yes to `GlyphCapability::RUNS` and `GlyphCapability::MASKS`; its compiler is a `GlyphReader`. ext-lvgl binds none of `draw/lv_draw_label.h`, whose calls take a string or a letter, so no run is drawn by glyph number. A run whose face has outlines is filled from `GlyphRun::outline()` as LVGL vector paths, one for each fill rule it answers, each in one call, with the solid and gradient paints every path takes. A run whose face has no outlines is drawn from `GlyphRun::mask()` at the frame's scale, one byte a pixel: `lv_draw_image()` of an `LV_COLOR_FORMAT_A8` buffer over the mask's memory, painted in the paint's color by the descriptor's `recolor`, in its place among the paths. It lands on a whole device pixel when the transform is a translation, and is turned and scaled by the descriptor's rotation and scale under a transform that keeps right angles. The mask and its buffer header are kept with the compiled picture, one for each frame scale, so a redraw asks the run for nothing. A run under a clip is left out with the rest of what the clip covers.
- **Images.** The engine is an `ImageEngine`, and answers yes to `ImageCapability::IMAGES` and `TRANSFORMS`; its compiler is an `ImageReader`. An image, or a part of one as memory of its own, is asked for premultiplied BGRA once, when its picture is first drawn. It is drawn as a rectangle LVGL's vector drawing fills with the image, in its place among the paths, under any transform and at its opacity; at its own size it is laid from a whole device pixel. `lv_draw_image()` is not used for it: that cuts a scaled image short of its last pixel's far edge, and can neither mirror nor shear. LVGL copies the pixels for the length of each draw. It reads them one way, so a sampling asked for changes nothing. An image or a part more than 16,383 pixels wide or 65,535 tall is left out and named as `SIZE`, and an image that does not give its pixels in that format, in packed rows at a 4-byte aligned address, as `IMAGES`.
- **What LVGL lacks** is left out, and the rest is drawn:

| Capability | Left out |
|---|---|
| `CLIP_TO_PATH` | what a clip covers, until the restore of its save, and a group with a clip, with all it holds: LVGL's vector descriptor has no clip path |
| `STROKE_DASHES` | a stroke whose dash offset is not 0: LVGL takes no offset |
| `STROKE_MITER_LIMIT` | a stroke with a miter join whose limit is not a whole number from 1 to 65535: LVGL takes a `uint16_t`, and a rounded limit would draw another join |
| `GRADIENT_UNLIMITED_STOPS` | the fill or stroke painted with more than 16 stops |
| `GlyphCapability::MASKS` | a glyph run of a face with no outlines painted with a gradient, since `recolor` is one color and ext-lvgl's image descriptor has no `bitmap_mask_src`; and one under a skew or a reflection, which the descriptor's rotation and scale cannot give |

The response's `missed` names the capabilities it missed; `supports()` answers beforehand, and one `CapabilityMissing` mail (`engine.capability.missing.lvgl`) goes out the first time each is missed, through topside's `RenderingEngineAdapter`. The design, with its evidence, is [`.okf/design/driver.md`](.okf/design/driver.md).

## Testing

See [.okf/runbooks/testing.md](.okf/runbooks/testing.md). The tests need ext-lvgl.

## License

MIT. See [LICENSE](LICENSE).
