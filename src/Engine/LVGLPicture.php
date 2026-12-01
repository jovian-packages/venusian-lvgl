<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_draw_vector_dsc_t;
use Surface\Contracts\Engines\Capability;

/**
 * A picture made ready for LVGL: its fills and strokes, and what the picture used that LVGL lacks. Its paths are
 * LVGL's, freed when the picture is.
 */
class LVGLPicture
{
    /**
     * @param list<LVGLItem> $items
     * @param array<string, Capability> $missed by the capability's value
     */
    public function __construct(
        public readonly array $items,
        public readonly array $missed,
    ) {}

    /**
     * Adds each fill and stroke to $dsc under $base, the transform from the picture's space to the layer's pixels.
     *
     * @param array{float, float, float, float, float, float} $base
     */
    public function add(lv_draw_vector_dsc_t $dsc, array $base): void
    {
        foreach($this->items as $item)
        {
            $item->add($dsc, $base);
        }
    }

    public function __destruct()
    {
        foreach($this->items as $item)
        {
            if($item->path->pointer() !== 0)
            {
                lv_vector_path_delete($item->path);
            }
        }
    }
}
