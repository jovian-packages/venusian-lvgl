<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_draw_vector_dsc_t;
use Surface\Contracts\Engines\EngineCapability;

/**
 * A picture made ready for LVGL: its fills, strokes and mask-only glyph runs, and what the picture used that LVGL
 * lacks. Its vector paths are LVGL's, freed when the picture is.
 */
class LVGLPicture
{
    /**
     * @param list<LVGLItem|LVGLMask> $items
     * @param array<string, EngineCapability> $missed by the capability's value
     */
    public function __construct(
        public readonly array $items,
        public readonly array $missed,
    ) {}

    /**
     * Adds each vector fill and stroke to $dsc under $base, the transform from the picture's space to the layer's pixels.
     *
     * @param array{float, float, float, float, float, float} $base
     */
    public function add(lv_draw_vector_dsc_t $dsc, array $base): void
    {
        foreach($this->items as $item)
        {
            if($item instanceof LVGLItem)
            {
                $item->add($dsc, $base);
            }
        }
    }

    public function __destruct()
    {
        foreach($this->items as $item)
        {
            if($item instanceof LVGLItem && $item->path->pointer() !== 0)
            {
                lv_vector_path_delete($item->path);
            }
        }
    }
}
