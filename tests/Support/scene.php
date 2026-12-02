<?php

declare(strict_types=1);

use Surface\Graphics\DrawList;
use Surface\NutsAndBolts\Color;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameRequest;
use Surface\Engines\FrameResponse;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Engines\OffscreenSurface;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Graphics\Recorder;
use Surface\Contracts\Engines\FrameHolds;
use Jovian\Rendering\LVGL\Engine\LVGLBuffer;
use Jovian\Rendering\LVGL\Engine\LVGLEngine;
use Surface\Contracts\Engines\DrawingSurface;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\NutsAndBolts\PathBuilder;

/*
| What the tests share: the engine and the recorder as an application reaches them, and small scenes on a 100 x 100
| frame. Pixels are checked at points well inside and well outside a shape.
*/

function engine(): LVGLEngine
{
    return app('engines')->driver('lvgl');
}

function recorder(): Recorder
{
    return app('graphics.recorders')->driver();
}

/** A group holding one picture for each closure, in order. */
function scene(Closure ...$pictures): Group
{
    $root = recorder()->group();
    foreach ($pictures as $draw) {
        $root->add(recorder()->record($draw));
    }

    return $root;
}

/** A picture of a $color square from ($x, $y), $side across. */
function square(float $x, float $y, float $side, Color $color): Picture
{
    return recorder()->record(fn (Painter $p) => $p->fill(box($p, $x, $y, $x + $side, $y + $side), $color));
}

function list_of(Group $root): DrawList
{
    return recorder()->list($root);
}

/** A new frame on a 100 x 100 surface that lends nothing. */
function frame(float $scale = 1.0): Frame
{
    return engine()->frame(new OffscreenSurface(100, 100, $scale));
}

function execute(Frame $frame, Group ...$roots): FrameResponse
{
    return engine()->execute(new FrameRequest($frame, array_map(list_of(...), $roots)));
}

/** $lists drawn into $frame as $holds says the frame is. */
function held(Frame $frame, FrameHolds $holds, DrawList ...$lists): FrameResponse
{
    return engine()->execute(new FrameRequest($frame, $lists, holds: $holds));
}

/** A new 100 x 100 frame with $root drawn into it. */
function drawn(Group $root, float $scale = 1.0): Frame
{
    $frame = frame($scale);
    execute($frame, $root);

    return $frame;
}

/** The closed rectangle from ($x0, $y0) to ($x1, $y1), as a new path or added to $into. */
function box(Painter|Recorder $from, float $x0, float $y0, float $x1, float $y1, ?PathBuilder $into = null): PathBuilder
{
    return ($into ?? $from->path())->moveTo($x0, $y0)->lineTo($x1, $y0)->lineTo($x1, $y1)->lineTo($x0, $y1)->close();
}

/** @return array{int, int, int, int} the pixel at ($x, $y) as red, green, blue, alpha */
function rgba(Frame $frame, int $x, int $y): array
{
    return pixelAt($frame->give(PixelMemory::class), $x, $y);
}

/**
 * One pixel of the memory a frame hands over, read by LVGL with the truth told to it: a draw buffer in the memory's
 * own format (the frame's own buffer, whose 1-bit palette is in it, or a header over lent memory) drawn with
 * lv_draw_image onto a cleared 1 x 1 ARGB8888 canvas placed so the pixel lands on it, and that one pixel read with
 * lv_canvas_get_px, raw for ARGB8888 (lv_canvas.c:227-228). LVGL widens every format to 8 bits a channel on the way;
 * a premultiplied pixel comes back straight.
 *
 * @return array{int, int, int, int} red, green, blue, alpha
 */
function pixelAt(PixelMemory $memory, int $x, int $y): array
{
    if ($x < 0 || $y < 0 || $x >= $memory->width || $y >= $memory->height) {
        throw new OutOfRangeException("The point {$x}, {$y} is outside a frame of {$memory->width} by {$memory->height}.");
    }
    if (LVGLEngine::format($memory->format, engine()->makes())?->paged()) {
        throw new RuntimeException('LVGL has no format for vertical pages: '.$memory->format->describe().' is read through topside\'s muxer.');
    }
    if ($memory->owner instanceof LVGLBuffer) {
        $image = $memory->owner->buffer;
    } else {
        $image = null;
        $cf = LVGLEngine::colorFormat($memory->format, engine()->makes()) ?? throw new RuntimeException('No LVGL format for '.$memory->format->describe());
        lv_draw_buf_init($image, $memory->width, $memory->height, $cf, $memory->stride, $memory->address, $memory->stride * $memory->height) === LV_RESULT_OK
            || throw new RuntimeException('LVGL refused a header over the memory.');
    }
    $one = lv_draw_buf_create(1, 1, LV_COLOR_FORMAT_ARGB8888, 0) ?? throw new RuntimeException('LVGL made no 1 x 1 buffer.');
    lv_draw_buf_clear($one, null);
    // a canvas is made on the default display; with every frame released there is none, so the reader keeps one
    static $display = null;
    if (is_null(lv_display_get_default())) {
        $display = lv_display_create(1, 1) ?? throw new RuntimeException('LVGL made no display.');
    }
    $canvas = lv_canvas_create(null) ?? throw new RuntimeException('LVGL made no canvas.');
    try {
        lv_canvas_set_draw_buf($canvas, $one);
        $layer = null;
        lv_canvas_init_layer($canvas, $layer);
        $dsc = new lv_draw_image_dsc_t();
        lv_draw_image_dsc_init($dsc);
        $dsc->src = $image;
        $at = new lv_area_t();
        $at->x1 = -$x;
        $at->y1 = -$y;
        $at->x2 = $memory->width - 1 - $x;
        $at->y2 = $memory->height - 1 - $y;
        lv_draw_image($layer, $dsc, $at);
        lv_canvas_finish_layer($canvas, $layer);
        $p = lv_canvas_get_px($canvas, 0, 0);

        return [$p->red, $p->green, $p->blue, $p->alpha];
    } finally {
        lv_obj_delete($canvas);
        lv_draw_buf_destroy($one);
    }
}

/**
 * $width x $height memory LVGL allocates and keeps, zeroed, described as a surface would lend it in $format. The
 * buffer is the owner; LVGL frees it at the end of the request.
 */
function lentMemory(int $width, int $height, FormatSpec $format, ?int $stride = null): PixelMemory
{
    $cf = LVGLEngine::colorFormat($format, engine()->makes()) ?? throw new RuntimeException('No LVGL format for '.$format->describe());
    $stride ??= lv_draw_buf_width_to_stride($width, $cf);
    $rows = intdiv($stride * $height + 3, 4);
    $owner = lv_draw_buf_create($rows, 1, LV_COLOR_FORMAT_ARGB8888, 0) ?? throw new RuntimeException('LVGL allocated no memory.');
    lv_draw_buf_clear($owner, null);

    return new PixelMemory(lv_draw_buf_goto_xy($owner, 0, 0), $width, $height, $stride, $format, $owner);
}

/**
 * A surface of $width x $height at $scale that lends $lent in each of $forms, and wants a frame of the engine's own
 * in $formats.
 *
 * @param list<FormatSpec> $formats
 */
function lending(int $width, int $height, float $scale, object $lent, array $forms = [PixelMemory::class], array $formats = []): DrawingSurface
{
    return new class($width, $height, $scale, $lent, $forms, $formats) implements DrawingSurface
    {
        public function __construct(
            private readonly int $width,
            private readonly int $height,
            private readonly float $scale,
            private readonly object $lent,
            private readonly array $forms,
            private readonly array $formats,
        ) {}

        public function size(): array
        {
            return [$this->width, $this->height];
        }

        public function scale(): float
        {
            return $this->scale;
        }

        public function lends(): array
        {
            return $this->forms;
        }

        public function lend(string $form): object
        {
            in_array($form, $this->forms, true) || throw EngineException::notLent($form, $this->forms);

            return $this->lent;
        }

        public function formats(): array
        {
            return $this->formats;
        }
    };
}

/** A frame on a $width x $height surface that lends memory in $format. */
function lentFrame(FormatSpec $format, int $width = 100, int $height = 100, float $scale = 1.0): Frame
{
    return engine()->frame(lending($width, $height, $scale, lentMemory($width, $height, $format)));
}

function red(): Color
{
    return new Color(1.0, 0.0, 0.0);
}

function blue(): Color
{
    return new Color(0.0, 0.0, 1.0);
}

function white(): Color
{
    return new Color(1.0, 1.0, 1.0);
}
