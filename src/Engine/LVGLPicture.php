<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_draw_vector_dsc_t;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Images\ImageException;

/**
 * A picture made ready for LVGL: its fills, strokes, images and mask-only glyph runs, and what the picture used that
 * LVGL lacks. Its vector paths are LVGL's, freed when the picture is.
 */
class LVGLPicture
{
    /**
     * @param list<LVGLItem|LVGLImage|LVGLMask> $items
     * @param array<string, EngineCapability> $missed by the capability's value
     * @param array<string, ImageException> $refused why each image left out had no pixels, by its message
     */
    public function __construct(
        public readonly array $items,
        public readonly array $missed,
        protected array $refused,
    ) {}

    /**
     * Why each image left out had no pixels, answered once.
     *
     * @return list<ImageException>
     */
    public function takeRefused(): array
    {
        $refused = array_values($this->refused);
        $this->refused = [];

        return $refused;
    }

    /**
     * Adds each vector fill, stroke and image to $dsc under $base, the transform from the picture's space to the layer's pixels.
     *
     * @param array{float, float, float, float, float, float} $base
     */
    public function add(lv_draw_vector_dsc_t $dsc, array $base): void
    {
        foreach($this->items as $item)
        {
            if(! $item instanceof LVGLMask)
            {
                $item->add($dsc, $base);
            }
        }
    }

    public function __destruct()
    {
        foreach($this->items as $item)
        {
            if(! $item instanceof LVGLMask && $item->path->pointer() !== 0)
            {
                lv_vector_path_delete($item->path);
            }
        }
    }
}
