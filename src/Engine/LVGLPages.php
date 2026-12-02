<?php

namespace Jovian\Rendering\LVGL\Engine;

use Surface\Contracts\Engines\EngineException;

/**
 * A frame's vertical pages: ceil(height / 8) pages of width bytes, one byte a column of 8 rows, in memory from LVGL's
 * own allocator, zeroed, freed when the last reference to this object goes. LVGL's I1 frame is the drawing; each page
 * is made from its 8-row band by lv_draw_i1_convert_to_vtiled(). Rows past the frame's height are zero in the I1
 * memory, so they are zero bits in the last page. LVGL is built on the C library's allocator (LV_STDLIB_CLIB), where
 * lv_free() is free() and reads no LVGL state, so the pages may outlive lv_deinit().
 */
class LVGLPages
{
    public readonly int $address;

    public readonly int $count;

    /**
     * @param int $width the frame's width, a multiple of 8
     * @param int $height the frame's height; the I1 memory holds ceil($height / 8) * 8 rows
     */
    public function __construct(public readonly int $width, int $height, public readonly bool $lowBitFirst)
    {
        $this->count = intdiv($height + 7, 8);
        $this->address = lv_malloc_zeroed($width * $this->count);
        if($this->address === 0)
        {
            throw new EngineException("LVGL's allocator had no {$width}x{$this->count} bytes for the frame's pages.");
        }
    }

    /**
     * Makes each page of $pages from the I1 rows at $first, $stride bytes a row. Each call is handed its own band and
     * its own page only: LVGL clears the page it is handed first (lv_draw_utils.c:245).
     *
     * @param iterable<int> $pages
     */
    public function make(iterable $pages, int $first, int $stride): void
    {
        foreach($pages as $page)
        {
            lv_draw_i1_convert_to_vtiled($first + $page * 8 * $stride, $stride * 8, $this->width, 8, $this->address + $page * $this->width, $this->width, $this->lowBitFirst);
        }
    }

    public function __destruct()
    {
        lv_free($this->address);
    }
}
