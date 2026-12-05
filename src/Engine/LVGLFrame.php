<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_obj_t;
use lv_area_t;
use lv_layer_t;
use lv_event_t;
use lv_point_t;
use lv_display_t;
use lv_color32_t;
use WeakReference;
use lv_draw_buf_t;
use lv_draw_image_dsc_t;
use lv_draw_vector_dsc_t;
use Surface\Graphics\DrawList;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Typography\MaskDepth;
use Surface\Contracts\NutsAndBolts\BitDepth;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\NutsAndBolts\PixelFormat;
use Surface\Contracts\Engines\EngineCapability;

/**
 * One frame's memory, the LVGL display on it, and the 32-bit source its lists are drawn into.
 *
 * A request draws the lists' paths with lv_draw_vector() into the source, LVGL's own ARGB8888 buffer the size of the
 * frame, the one layer LVGL's vector drawing is correct on. A second header over the same memory says what it truly
 * holds, ARGB8888_PREMULTIPLIED, and LVGL's image blend composites it into the frame's memory in the memory's format:
 *
 * - through the display, in DIRECT mode, for a request whose frame holds nothing or its last draw. The display's
 *   bottom layer is black, so what nothing covers is zero in every format.
 * - through a canvas layer over the frame's memory, for a request whose frame holds a backdrop: inside an area it
 *   redraws, the display clears a format with alpha (lv_refr.c:1066-1069) and paints its opaque bottom layer under
 *   one without (lv_display.c:165-170), and the canvas does neither.
 *
 * A frame in vertical pages draws into an I1 frame of its own as above, its rows grown to the next multiple of 8 and
 * zeroed, and gives a page buffer beside it: ceil(height / 8) pages of width bytes, made from the I1 frame by pages
 * after each draw, only the pages the flushed areas touch. The rows past the height are zero, and so are their bits.
 *
 * The width and height are pixels, and the scale is how many pixels one drawing unit covers: it is the transform of the
 * root of each request's walk. A frame lives within one PHP request: ext-lvgl ends LVGL (lv_deinit()) at request
 * shutdown, which for an application is its whole run.
 */
class LVGLFrame implements Frame
{
    protected ?PixelMemory $memory;

    protected ?lv_display_t $display;

    protected ?LVGLBuffer $source;

    /** The source's memory as LVGL draws vectors into it. */
    protected lv_draw_buf_t $sourceArgb;

    /** The same memory as what it holds, the image the display and the canvas composite. */
    protected lv_draw_buf_t $sourcePremultiplied;

    /** The canvas whose layers draw into the source, a group's buffer and, for a backdrop, the frame's memory. */
    protected ?lv_obj_t $canvas;

    /** Whether the display's draw callback composites the source; false while LVGL refreshes on its own. */
    protected bool $compositing = false;

    /** Whether the last request drawn into this memory was a finished draw through the display. */
    protected bool $holdsDisplay = false;

    /** @var array<string, array{WeakReference, array, list<float>, array{int, int, int, int}|null}>|null the pictures the last draw through the display drew, by place */
    protected ?array $lastDrawn = null;

    /** @var list<array{WeakReference<DrawList>, int}> the lists the last draw through the display drew, held weakly, in order, each with its revision then */
    protected array $lastLists = [];

    /** @var list<EngineCapability> what the lists the last draw through the display drew used that LVGL lacks */
    protected array $lastMissed = [];

    /** @var list<array{int, int, int, int}> the areas the flush callable was handed in this request, as x, y, width, height */
    protected array $flushed = [];

    protected readonly int $colorFormat;

    protected readonly int $width;

    protected readonly int $height;

    /** The page buffer a frame in vertical pages gives, held by its LVGLPages; null for every other format. */
    protected ?PixelMemory $pageMemory;

    /** The owner of $pageMemory, which makes its pages. */
    protected ?LVGLPages $pages;

    /**
     * @param LVGLBuffer|null $own the frame's own memory, when it has no lent memory
     * @param PixelMemory|null $pages the page buffer given in place of $memory, owned by an LVGLPages
     */
    protected function __construct(
        protected readonly LVGLEngine $engine,
        PixelMemory $memory,
        protected readonly float $scale,
        protected readonly ?LVGLBuffer $own,
        ?PixelMemory $pages = null,
    ) {
        $this->memory = $memory;
        $this->pageMemory = $pages;
        $this->pages = is_null($pages) ? null : ($pages->owner instanceof LVGLPages ? $pages->owner : throw new EngineException('A page buffer is owned by an '.LVGLPages::class.'.'));
        $this->width = $memory->width;
        $this->height = $memory->height;
        $this->colorFormat = LVGLEngine::colorFormat($memory->format, $engine->makes())
            ?? throw new EngineException("LVGL does not draw {$memory->format->describe()}.");
        $this->source = new LVGLBuffer(LVGLEngine::made(lv_draw_buf_create($this->width, $this->height, LV_COLOR_FORMAT_ARGB8888, 0), 'lv_draw_buf_create'));
        $this->sourceArgb = $this->source->buffer;
        $this->sourcePremultiplied = self::header($this->source->buffer, LV_COLOR_FORMAT_ARGB8888_PREMULTIPLIED, 0, 0, $this->width, $this->height, lv_draw_buf_width_to_stride($this->width, LV_COLOR_FORMAT_ARGB8888));
        $this->display = $this->display();
        $this->canvas = $this->canvas($this->display);
    }

    /**
     * A frame in memory of its own: LVGL's draw buffer in $format, zeroed, outside PHP's memory_limit. Its PixelMemory
     * states the address of the first pixel, LVGL's stride for the width (it pads no rows), and an owner that frees
     * the buffer when the last reference to it goes. A 1-bit buffer holds its palette, 8 bytes before the pixels: index
     * 0 black, 1 white.
     */
    public static function own(LVGLEngine $engine, int $width, int $height, float $scale, FormatSpec $format): static
    {
        if($width < 1 || $height < 1)
        {
            throw new EngineException("LVGL cannot make a {$width}x{$height} frame: each side is at least 1.");
        }
        $entry = LVGLEngine::format($format, $engine->makes()) ?? throw new EngineException("LVGL does not make {$format->describe()}.");
        $cf = $entry->colorFormat;
        $rows = $height;
        $drawn = $format;
        if($entry->paged())
        {
            if($width % 8 !== 0)
            {
                throw new EngineException("LVGL cannot make {$format->describe()} {$width} wide: lv_draw_i1_convert_to_vtiled() takes a width that is a multiple of 8 (lv_draw_utils.c:240).");
            }
            // every page is converted from a band of 8 rows (lv_draw_utils.c:240): the last one too
            $rows = intdiv($height + 7, 8) * 8;
            $drawn = new FormatSpec(PixelFormat::MONO_HORIZONTAL, BitDepth::B1);
        }
        $own = new LVGLBuffer(LVGLEngine::made(lv_draw_buf_create($width, $rows, $cf, 0), 'lv_draw_buf_create'));
        lv_draw_buf_clear($own->buffer, null);
        if($cf === LV_COLOR_FORMAT_I1)
        {
            lv_draw_buf_set_palette($own->buffer, 0, self::color32(0, 0, 0));
            lv_draw_buf_set_palette($own->buffer, 1, self::color32(255, 255, 255));
        }
        $memory = new PixelMemory(lv_draw_buf_goto_xy($own->buffer, 0, 0), $width, $height, lv_draw_buf_width_to_stride($width, $cf), $drawn, $own);
        $pages = null;
        if($entry->paged())
        {
            $owner = new LVGLPages($width, $height, $entry->pagesLowBitFirst);
            $pages = new PixelMemory($owner->address, $width, $height, $width, $format, $owner);
        }

        return new static($engine, $memory, $scale, $own, $pages);
    }

    /** A frame in the memory a surface lent; the PixelMemory is kept with it, and so is its owner. */
    public static function lent(LVGLEngine $engine, PixelMemory $memory, float $scale): static
    {
        return new static($engine, $memory, $scale, null);
    }

    public function size(): array
    {
        return [$this->width, $this->height];
    }

    public function scale(): float
    {
        return $this->scale;
    }

    public function gives(): array
    {
        return [PixelMemory::class];
    }

    public function give(string $form): PixelMemory
    {
        $memory = $this->kept();
        $form === PixelMemory::class || throw EngineException::formNotGiven($form, $this->gives());

        return $this->pageMemory ?? $memory;
    }

    /**
     * Draws $lists in order, the first under the rest, as $holds says the memory is.
     *
     * @param list<DrawList> $lists
     * @return array{list<array{int, int, int, int}>, list<EngineCapability>} the regions changed and what the lists used that LVGL lacks
     */
    public function draw(array $lists, FrameHolds $holds): array
    {
        [$changed, $missed] = $this->drawn($lists, $holds);
        if(! is_null($this->pages) && $changed !== [])
        {
            $changed = $this->paged($changed);
        }

        return [$changed, $missed];
    }

    /**
     * Makes the pages $changed touches from the I1 frame, and answers $changed with each region's top and bottom grown
     * to whole pages, inside the frame. The loop is over pages: LVGL converts each.
     *
     * @param list<array{int, int, int, int}> $changed
     * @return list<array{int, int, int, int}>
     */
    protected function paged(array $changed): array
    {
        $memory = $this->kept();
        $pages = [];
        foreach($changed as $index => [$x, $y, $w, $h])
        {
            $first = $y >> 3;
            $last = ($y + $h - 1) >> 3;
            for($page = $first; $page <= $last; $page++)
            {
                $pages[$page] = $page;
            }
            $top = $first * 8;
            $changed[$index] = [$x, $top, $w, min(($last + 1) * 8, $this->height) - $top];
        }
        $this->pages?->make($pages, $memory->address, $memory->stride);

        return $changed;
    }

    /**
     * Draws $lists into the frame's memory as draw() says.
     *
     * @param list<DrawList> $lists
     * @return array{list<array{int, int, int, int}>, list<EngineCapability>}
     */
    protected function drawn(array $lists, FrameHolds $holds): array
    {
        $this->kept();
        $whole = [[0, 0, $this->width, $this->height]];
        $trusted = $this->holdsDisplay && ! is_null($this->lastDrawn);
        // a list says when anything in its tree changes (DrawList::revision()): the same lists at the same revisions
        // as the last draw through the display change nothing, and are answered with no walk and no call into LVGL
        if($holds === FrameHolds::LAST_DRAW && $trusted && $this->sameLists($lists))
        {
            return [[], $this->lastMissed];
        }
        $this->holdsDisplay = false;

        $walker = new LVGLWalker($this->engine->kept, $this->scale, $this->width, $this->height);
        foreach($lists as $index => $list)
        {
            $walker->list($index);
            $list->read($walker);
        }

        if($holds === FrameHolds::BACKDROP)
        {
            $this->drawSource($walker->root);
            $this->composite($this->target(), $this->sourcePremultiplied, 255, [0, 0, $this->width - 1, $this->height - 1]);

            return [$whole, $walker->missed()];
        }

        $areas = $holds === FrameHolds::LAST_DRAW && $trusted ? self::changes($this->lastDrawn, $walker->drawn, LV_INV_BUF_SIZE) : null;
        if(! is_null($areas))
        {
            $areas = self::merged($areas);
            foreach($areas as $area)
            {
                $this->drawRegion($walker->root, $area);
            }
            $changed = [];
            if($areas !== [])
            {
                $this->refresh($areas);
                $changed = $this->flushed;
            }
        }
        else
        {
            $this->drawSource($walker->root);
            $this->refresh(null);
            $changed = $whole;
        }
        $this->lastDrawn = $walker->drawn;
        $this->lastLists = array_map(static fn (DrawList $list): array => [WeakReference::create($list), $list->revision()], array_values($lists));
        $this->lastMissed = $walker->missed();
        $this->holdsDisplay = true;

        return [$changed, $walker->missed()];
    }

    /**
     * Whether $lists are the objects the last draw through the display drew, in the same order, each at the revision
     * it had then.
     *
     * @param list<DrawList> $lists
     */
    protected function sameLists(array $lists): bool
    {
        $lists = array_values($lists);
        if(count($lists) !== count($this->lastLists))
        {
            return false;
        }
        foreach($lists as $index => $list)
        {
            [$was, $revision] = $this->lastLists[$index];
            if($was->get() !== $list || $list->revision() !== $revision)
            {
                return false;
            }
        }

        return true;
    }

    /**
     * The areas a request changes, from the pictures the last request drew through the display and this one's, each by
     * its place: the box of each picture gone, of each new one, and the old and new boxes of each whose picture,
     * transform, group opacities or box differ. A change of order is found by the pictures in both whose order differs:
     * those outside the longest run kept in order moved, and each adds its old and new boxes. A pixel whose stack
     * changed lies where a moved picture overlaps one it crossed, inside the moved picture's box.
     *
     * A display holds $limit invalid areas, LV_INV_BUF_SIZE, and one more makes LVGL refresh the whole screen
     * (lv_refr.c:339-341): past it nothing is partial, so the areas stop being collected and null is answered.
     *
     * @param array<string, array{WeakReference, array, list<float>, array{int, int, int, int}|null}> $old
     * @param array<string, array{WeakReference, array, list<float>, array{int, int, int, int}|null}> $new
     * @return list<array{int, int, int, int}>|null each x0, y0, x1, y1, inclusive; null for more than $limit
     */
    protected static function changes(array $old, array $new, int $limit): ?array
    {
        $areas = [];
        $add = static function (?array $box) use (&$areas, $limit): bool {
            if(! is_null($box))
            {
                $areas[] = $box;
            }

            return count($areas) <= $limit;
        };
        foreach($old as $place => [, , , $box])
        {
            if(! isset($new[$place]) && ! $add($box))
            {
                return null;
            }
        }
        $oldOrder = array_flip(array_keys($old));
        $common = [];
        foreach($new as $place => $drawn)
        {
            if(! isset($old[$place]))
            {
                if(! $add($drawn[3]))
                {
                    return null;
                }
                continue;
            }
            $was = $old[$place];
            if(($was[0]->get() !== $drawn[0]->get() || $was[1] != $drawn[1] || $was[2] != $drawn[2] || $was[3] != $drawn[3])
                && (! $add($was[3]) || ! $add($drawn[3])))
            {
                return null;
            }
            $common[] = $place;
        }

        // where two pictures' order changed they overlap, and the overlap lies inside the moved one's box
        $kept = self::inOrder(array_map(static fn (string $place): int => $oldOrder[$place], $common));
        foreach($common as $index => $moved)
        {
            if(! isset($kept[$index]) && (! $add($old[$moved][3]) || ! $add($new[$moved][3])))
            {
                return null;
            }
        }

        return $areas;
    }

    /**
     * The positions in $sequence of a longest strictly increasing run.
     *
     * @param list<int> $sequence
     * @return array<int, true>
     */
    protected static function inOrder(array $sequence): array
    {
        // in the common case nothing moved: the whole sequence is the run, seen in one pass
        $ordered = true;
        $previous = -1;
        foreach($sequence as $value)
        {
            if($value <= $previous)
            {
                $ordered = false;
                break;
            }
            $previous = $value;
        }
        if($ordered)
        {
            return array_fill_keys(array_keys($sequence), true);
        }

        $tails = [];
        $tailAt = [];
        $before = [];
        foreach($sequence as $i => $value)
        {
            $low = 0;
            $high = count($tails);
            while($low < $high)
            {
                $mid = intdiv($low + $high, 2);
                $tails[$mid] < $value ? $low = $mid + 1 : $high = $mid;
            }
            $tails[$low] = $value;
            $tailAt[$low] = $i;
            $before[$i] = $low > 0 ? $tailAt[$low - 1] : null;
        }
        $kept = [];
        for($i = $tailAt[count($tails) - 1] ?? null; ! is_null($i); $i = $before[$i])
        {
            $kept[$i] = true;
        }

        return $kept;
    }

    /**
     * $areas with every two that overlap or touch joined into the box of both, until none do.
     *
     * @param list<array{int, int, int, int}> $areas
     * @return list<array{int, int, int, int}>
     */
    protected static function merged(array $areas): array
    {
        $joined = true;
        while($joined)
        {
            $joined = false;
            foreach($areas as $i => $a)
            {
                foreach($areas as $j => $b)
                {
                    if($j <= $i || $a[0] > $b[2] + 1 || $b[0] > $a[2] + 1 || $a[1] > $b[3] + 1 || $b[1] > $a[3] + 1)
                    {
                        continue;
                    }
                    $areas[$i] = LVGLNode::union($a, $b);
                    unset($areas[$j]);
                    $joined = true;
                    continue 3;
                }
            }
        }

        return array_values($areas);
    }

    /**
     * Draws the walk's nodes into $area of the source only: a header over the source from the area's first pixel, at
     * the source's stride, cleared and drawn with what meets the area, translated by the area's corner. The header's
     * declared size is stride x height, which lv_draw_buf_init asks for (lv_draw_buf.c:249-252); an area reaching the
     * source's last row starts at column 0, so those bytes lie inside the source.
     *
     * @param array{int, int, int, int} $area
     */
    protected function drawRegion(LVGLNode $root, array $area): void
    {
        [$x0, $y0, $x1, $y1] = $area;
        if($y1 === $this->height - 1)
        {
            $x0 = 0;
        }
        $w = $x1 - $x0 + 1;
        $h = $y1 - $y0 + 1;
        $stride = lv_draw_buf_width_to_stride($this->width, LV_COLOR_FORMAT_ARGB8888);
        $argb = self::header($this->sourceArgb, LV_COLOR_FORMAT_ARGB8888, $x0, $y0, $w, $h, $stride);
        $premultiplied = self::header($this->sourceArgb, LV_COLOR_FORMAT_ARGB8888_PREMULTIPLIED, $x0, $y0, $w, $h, $stride);
        lv_draw_buf_clear($argb, self::area(0, 0, $w - 1, $h - 1));
        $this->drawNodes($argb, $premultiplied, $x0, $y0, $root->children, [$x0, $y0, $x1, $y1]);
    }

    /** Lets the display, the source and the canvas go. The frame's own memory lives on while a PixelMemory given holds it. */
    public function release(): void
    {
        if(is_null($this->memory))
        {
            return;
        }
        $this->memory = null;
        // the canvas is a screen of the display and goes with it
        $this->canvas = null;
        if(! is_null($this->display) && $this->display->pointer() !== 0)
        {
            lv_display_delete($this->display);
        }
        $this->display = null;
        $this->source?->destroy();
        $this->source = null;
        // the page buffer goes after the display, when the last PixelMemory given for it goes too, as the frame's own memory does
        $this->pageMemory = null;
        $this->pages = null;
    }

    protected function kept(): PixelMemory
    {
        return $this->memory ?? throw new EngineException('This frame was released.');
    }

    /**
     * The display on the frame's memory: its color format, the memory as its one buffer in DIRECT mode so what it does
     * not redraw stays, a black bottom layer, a flush callable that records each area and says it is done, and one
     * object the frame's size whose draw callback composites the source.
     */
    protected function display(): lv_display_t
    {
        $memory = $this->kept();
        $display = LVGLEngine::made(lv_display_create($this->width, $this->height), 'lv_display_create');
        lv_display_set_color_format($display, $this->colorFormat);
        // by address, own memory too: a draw buffer handed with lv_display_set_draw_buffers is let go with the display,
        // and the frame's own memory outlives it. Its start and size are the buffer's own, a 1-bit palette included.
        [$start, $size] = is_null($this->own)
            ? [$memory->address, $memory->stride * $this->height]
            : [$this->own->buffer->data, $this->own->buffer->data_size];
        lv_display_set_buffers_with_stride($display, $start, 0, $size, $memory->stride, LV_DISPLAY_RENDER_MODE_DIRECT);
        // LVGL refuses a buffer by logging and returning (lv_display.c:551-555): it is checked by what it holds
        $buffer = lv_display_get_buf_active($display);
        if(is_null($buffer) || lv_draw_buf_goto_xy($buffer, 0, 0) !== $memory->address)
        {
            lv_display_delete($display);
            throw new EngineException("LVGL did not take the frame's memory at address {$memory->address} as its display's buffer.");
        }
        lv_obj_set_style_bg_color(LVGLEngine::made(lv_display_get_layer_bottom($display), 'lv_display_get_layer_bottom'), lv_color_make(0, 0, 0), 0);
        // LVGL holds the callables, out of PHP's sight: they hold the frame weakly, so a frame dropped is let go
        $frame = WeakReference::create($this);
        lv_display_set_flush_cb($display, static function (lv_display_t $display, lv_area_t $area, int $pixels) use ($frame): void {
            $frame->get()?->flushedArea($area);
            lv_display_flush_ready($display);
        });
        $object = LVGLEngine::made(lv_obj_create(LVGLEngine::made(lv_display_get_screen_active($display), 'lv_display_get_screen_active')), 'lv_obj_create');
        lv_obj_set_pos($object, 0, 0);
        lv_obj_set_size($object, $this->width, $this->height);
        lv_obj_add_event_cb($object, static function (lv_event_t $event) use ($frame): void {
            $frame->get()?->composited($event);
        }, LV_EVENT_DRAW_MAIN, null);

        return $display;
    }

    /** The flush callable's work: records the area LVGL wrote, as x, y, width, height. */
    protected function flushedArea(lv_area_t $area): void
    {
        $this->flushed[] = [$area->x1, $area->y1, $area->x2 - $area->x1 + 1, $area->y2 - $area->y1 + 1];
    }

    /** The draw callback's work: the source, as what it holds, composited onto the layer LVGL is refreshing. */
    protected function composited(lv_event_t $event): void
    {
        if($this->compositing)
        {
            lv_draw_image(LVGLEngine::made(lv_event_get_layer($event), 'lv_event_get_layer'), $this->image($this->sourcePremultiplied, 255), self::area(0, 0, $this->width - 1, $this->height - 1));
        }
    }

    public function __destruct()
    {
        $this->release();
    }

    /**
     * The frame's canvas: a screen of its own display that is never loaded, so no refresh draws it, and it goes with
     * the display. lv_canvas_create(NULL) makes a screen on the default display, which is set to the frame's for the
     * call and put back after.
     */
    protected function canvas(lv_display_t $display): lv_obj_t
    {
        $default = lv_display_get_default();
        lv_display_set_default($display);
        try {
            return LVGLEngine::made(lv_canvas_create(null), 'lv_canvas_create');
        } finally {
            if(! is_null($default) && $default->pointer() !== 0)
            {
                lv_display_set_default($default);
            }
        }
    }

    /**
     * Invalidates $areas of the display, or its whole screen when null, and refreshes it once: LVGL redraws only what
     * was invalidated and hands each area to the flush callable.
     *
     * @param list<array{int, int, int, int}>|null $areas each x0, y0, x1, y1, inclusive
     */
    protected function refresh(?array $areas): void
    {
        $display = $this->display ?? throw new EngineException('This frame was released.');
        $screen = LVGLEngine::made(lv_display_get_screen_active($display), 'lv_display_get_screen_active');
        if(is_null($areas))
        {
            lv_obj_invalidate($screen);
        }
        else
        {
            foreach($areas as [$x0, $y0, $x1, $y1])
            {
                lv_obj_invalidate_area($screen, self::area($x0, $y0, $x1, $y1));
            }
        }
        $this->flushed = [];
        $this->compositing = true;
        try {
            lv_refr_now($display);
        } finally {
            $this->compositing = false;
        }
    }

    /** Draws the walk's nodes into the whole source, cleared first. */
    protected function drawSource(LVGLNode $root): void
    {
        lv_draw_buf_clear($this->sourceArgb, self::area(0, 0, $this->width - 1, $this->height - 1));
        $this->drawNodes($this->sourceArgb, $this->sourcePremultiplied, 0, 0, $root->children);
    }

    /**
     * Draws $nodes into $argb, whose pixel (0, 0) is the frame's ($x, $y). Fills and strokes go into one vector
     * descriptor on a canvas layer over $argb; a group whose opacity is below 1 is drawn into a buffer of its own,
     * the size of its box, and composited at its opacity through $premultiplied, the same memory as what it holds.
     * With an $area (x0, y0, x1, y1 in the frame's pixels), only what meets it is drawn: LVGL's vector drawing does
     * not leave out a path outside its layer, so a region costs what its own paths cost.
     *
     * @param list<LVGLNode> $nodes
     * @param array{int, int, int, int}|null $area
     */
    protected function drawNodes(lv_draw_buf_t $argb, lv_draw_buf_t $premultiplied, int $x, int $y, array $nodes, ?array $area = null): void
    {
        $offset = [1.0, 0.0, 0.0, 1.0, (float) -$x, (float) -$y];
        $run = null;
        foreach($this->flatten($nodes) as $node)
        {
            if(! is_null($area) && ! self::meets($node->box, $area))
            {
                continue;
            }
            if(! is_null($node->picture))
            {
                $base = LVGLCompiler::multiply($offset, $node->base);
                foreach($node->picture->items as $item)
                {
                    if($item instanceof LVGLItem)
                    {
                        $run ??= $this->open($argb);
                        $item->add($run[1], $base);
                        continue;
                    }
                    if(! is_null($run))
                    {
                        $this->close(...$run);
                        $run = null;
                    }
                    $this->drawMask($premultiplied, $item, $base);
                }
                continue;
            }
            if(! is_null($run))
            {
                $this->close(...$run);
                $run = null;
            }
            $this->drawGroup($premultiplied, $x, $y, $node, $area);
        }
        if(! is_null($run))
        {
            $this->close(...$run);
        }
    }

    /**
     * $nodes in paint order with each group of opacity 1 opened in place: what remains is pictures and the groups that
     * are drawn into a buffer of their own.
     *
     * @param list<LVGLNode> $nodes
     * @return list<LVGLNode>
     */
    protected function flatten(array $nodes): array
    {
        $flat = [];
        foreach($nodes as $node)
        {
            if(is_null($node->picture) && $node->opacity >= 1.0)
            {
                array_push($flat, ...$this->flatten($node->children));
                continue;
            }
            $flat[] = $node;
        }

        return $flat;
    }

    /**
     * A group below opacity 1: its children drawn into an ARGB8888 buffer the size of its box, cut to $area when one
     * is given, then that buffer, seen as what it holds, composited at the group's opacity into $premultiplied, whose
     * pixel (0, 0) is the frame's ($x, $y). The buffer is freed when it has been composited: the source keeps the
     * composite, so what a buffer held outside a later area would never be read again.
     *
     * @param array{int, int, int, int}|null $area
     */
    protected function drawGroup(lv_draw_buf_t $premultiplied, int $x, int $y, LVGLNode $group, ?array $area = null): void
    {
        $box = is_null($area) ? $group->box : self::intersection($group->box, $area);
        if(is_null($box))
        {
            return;
        }
        [$x0, $y0, $x1, $y1] = $box;
        $w = $x1 - $x0 + 1;
        $h = $y1 - $y0 + 1;
        $buffer = new LVGLBuffer(LVGLEngine::made(lv_draw_buf_create($w, $h, LV_COLOR_FORMAT_ARGB8888, 0), 'lv_draw_buf_create'));
        try {
            lv_draw_buf_clear($buffer->buffer, self::area(0, 0, $w - 1, $h - 1));
            $seen = self::header($buffer->buffer, LV_COLOR_FORMAT_ARGB8888_PREMULTIPLIED, 0, 0, $w, $h, lv_draw_buf_width_to_stride($w, LV_COLOR_FORMAT_ARGB8888));
            $this->drawNodes($buffer->buffer, $seen, $x0, $y0, $group->children, $area);
            $this->composite($premultiplied, $seen, (int) round($group->opacity * 255), [$x0 - $x, $y0 - $y, $x1 - $x, $y1 - $y]);
        } finally {
            $buffer->destroy();
        }
    }

    /**
     * A canvas layer over $argb with one vector descriptor on it.
     *
     * @return array{lv_layer_t, lv_draw_vector_dsc_t}
     */
    protected function open(lv_draw_buf_t $argb): array
    {
        $canvas = $this->canvas ?? throw new EngineException('This frame was released.');
        lv_canvas_set_draw_buf($canvas, $argb);
        $layer = null;
        lv_canvas_init_layer($canvas, $layer);

        return [$layer, LVGLEngine::made(lv_draw_vector_dsc_create($layer), 'lv_draw_vector_dsc_create')];
    }

    /** Draws what the descriptor holds and finishes the layer. */
    protected function close(lv_layer_t $layer, lv_draw_vector_dsc_t $dsc): void
    {
        try {
            lv_draw_vector($dsc);
        } finally {
            lv_draw_vector_dsc_delete($dsc);
            lv_canvas_finish_layer($this->canvas ?? throw new EngineException('This frame was released.'), $layer);
        }
    }

    /**
     * Draws one mask-only glyph run onto $premultiplied via lv_draw_image() of an LV_COLOR_FORMAT_A8 buffer over the
     * mask's address, recolored with its solid paint. Upright translations snap to whole device pixels; orthogonal
     * rotations and scales use LVGL's image transform; skew and reflection are left out (reported by LVGLWalker).
     *
     * @param array{float, float, float, float, float, float} $base
     */
    protected function drawMask(lv_draw_buf_t $premultiplied, LVGLMask $item, array $base): void
    {
        $total = LVGLCompiler::multiply($base, $item->matrix);
        $decomposed = LVGLMask::decompose($total, $this->scale);
        if(is_null($decomposed))
        {
            return;
        }
        $mask = $item->run->mask($this->scale, MaskDepth::ONE_BYTE);
        if(is_null($mask) || $mask->width <= 0 || $mask->height <= 0)
        {
            return;
        }

        $maskBuffer = self::header(null, LV_COLOR_FORMAT_A8, 0, 0, $mask->width, $mask->height, $mask->stride, $mask->address);
        [$r, $g, $b, $a] = $item->color;
        $dsc = new lv_draw_image_dsc_t();
        lv_draw_image_dsc_init($dsc);
        $dsc->src = $maskBuffer;
        $dsc->recolor = lv_color_make($r, $g, $b);
        $dsc->opa = $a;

        if($decomposed['upright'])
        {
            $px = (int) floor($total[4] + 0.5) + $mask->left;
            $py = (int) floor($total[5] + 0.5) + $mask->top;
        }
        else
        {
            $mx = $total[0] * ($mask->left / $this->scale) + $total[2] * ($mask->top / $this->scale) + $total[4];
            $my = $total[1] * ($mask->left / $this->scale) + $total[3] * ($mask->top / $this->scale) + $total[5];
            $px = (int) round($mx);
            $py = (int) round($my);
            $pivot = new lv_point_t();
            $pivot->x = 0;
            $pivot->y = 0;
            $dsc->pivot = $pivot;
            $dsc->rotation = $decomposed['rotation'];
            $dsc->scale_x = $decomposed['scaleX'];
            $dsc->scale_y = $decomposed['scaleY'];
            $dsc->antialias = 1;
        }

        $at = self::area($px, $py, $px + $mask->width - 1, $py + $mask->height - 1);
        $canvas = $this->canvas ?? throw new EngineException('This frame was released.');
        lv_canvas_set_draw_buf($canvas, $premultiplied);
        $layer = null;
        lv_canvas_init_layer($canvas, $layer);
        try {
            lv_draw_image($layer, $dsc, $at);
        } finally {
            lv_canvas_finish_layer($canvas, $layer);
        }
    }

    /**
     * Draws $image at $opacity into $target, at $at (x0, y0, x1, y1, inclusive, in $target's pixels), on a canvas
     * layer over $target: nothing outside the image is touched.
     *
     * @param array{int, int, int, int} $at
     */
    protected function composite(lv_draw_buf_t $target, lv_draw_buf_t $image, int $opacity, array $at): void
    {
        $canvas = $this->canvas ?? throw new EngineException('This frame was released.');
        lv_canvas_set_draw_buf($canvas, $target);
        $layer = null;
        lv_canvas_init_layer($canvas, $layer);
        try {
            lv_draw_image($layer, $this->image($image, $opacity), self::area(...$at));
        } finally {
            lv_canvas_finish_layer($canvas, $layer);
        }
    }

    /** The frame's memory as LVGL's draw buffer in its own format: its own buffer, or a header over lent memory. */
    protected function target(): lv_draw_buf_t
    {
        $memory = $this->kept();
        if(! is_null($this->own))
        {
            return $this->own->buffer;
        }

        return self::header(null, $this->colorFormat, 0, 0, $this->width, $this->height, $memory->stride, $memory->address);
    }

    protected function image(lv_draw_buf_t $source, int $opacity): lv_draw_image_dsc_t
    {
        $dsc = new lv_draw_image_dsc_t();
        lv_draw_image_dsc_init($dsc);
        $dsc->src = $source;
        $dsc->opa = $opacity;

        return $dsc;
    }

    /**
     * A draw buffer header in $cf over memory: $of's from its pixel ($x, $y), or $address, $width x $height at
     * $stride. Its declared size is $stride x $height, the least lv_draw_buf_init takes (lv_draw_buf.c:249-252).
     */
    protected static function header(?lv_draw_buf_t $of, int $cf, int $x, int $y, int $width, int $height, int $stride, int $address = 0): lv_draw_buf_t
    {
        $header = null;
        $at = is_null($of) ? $address : lv_draw_buf_goto_xy($of, $x, $y);
        $result = lv_draw_buf_init($header, $width, $height, $cf, $stride, $at, $stride * $height);
        if($result !== LV_RESULT_OK || is_null($header))
        {
            throw new EngineException("LVGL refused a draw buffer header of {$width}x{$height} at stride {$stride}: result {$result}.");
        }

        return $header;
    }

    /**
     * @param array{int, int, int, int}|null $box
     * @param array{int, int, int, int} $area
     */
    protected static function meets(?array $box, array $area): bool
    {
        return ! is_null($box) && $box[0] <= $area[2] && $area[0] <= $box[2] && $box[1] <= $area[3] && $area[1] <= $box[3];
    }

    /**
     * @param array{int, int, int, int}|null $box
     * @param array{int, int, int, int} $area
     * @return array{int, int, int, int}|null
     */
    protected static function intersection(?array $box, array $area): ?array
    {
        return self::meets($box, $area)
            ? [max($box[0], $area[0]), max($box[1], $area[1]), min($box[2], $area[2]), min($box[3], $area[3])]
            : null;
    }

    protected static function area(int $x0, int $y0, int $x1, int $y1): lv_area_t
    {
        $area = new lv_area_t();
        $area->x1 = $x0;
        $area->y1 = $y0;
        $area->x2 = $x1;
        $area->y2 = $y1;

        return $area;
    }

    protected static function color32(int $red, int $green, int $blue): lv_color32_t
    {
        $color = new lv_color32_t();
        $color->red = $red;
        $color->green = $green;
        $color->blue = $blue;
        $color->alpha = 255;

        return $color;
    }
}
