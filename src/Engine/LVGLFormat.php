<?php

namespace Jovian\Rendering\LVGL\Engine;

use Surface\NutsAndBolts\FormatSpec;

/**
 * One format the engine states: the format, the color format LVGL's display draws it in, whether LVGL draws it into
 * lent memory, and, for vertical pages, the bit order lv_draw_i1_convert_to_vtiled() writes them in from the I1 frame
 * (true for low bit first). A format with pages is made from the I1 frame by pages and is never lent.
 */
readonly class LVGLFormat
{
    public function __construct(
        public FormatSpec $spec,
        public int $colorFormat,
        public bool $drawsLent,
        public ?bool $pagesLowBitFirst = null,
    ) {}

    /** Whether the frame's pixels are made from the I1 frame by pages. */
    public function paged(): bool
    {
        return ! is_null($this->pagesLowBitFirst);
    }
}
