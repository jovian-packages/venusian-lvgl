<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_draw_buf_t;
use lv_vector_path_t;
use lv_draw_image_dsc_t;
use lv_draw_vector_dsc_t;
use Surface\Engines\PixelMemory;
use Surface\Contracts\Engines\EngineException;

/**
 * One image of a compiled picture: a header over its pixels where they lie, a rectangle of its size that LVGL fills
 * with them, the transform current in the picture, and the opacity as a byte. It holds the pixels.
 *
 * The header is ARGB8888 and flagged premultiplied: a vector fill takes no other color format
 * (lv_draw_sw_vector.c:304), and the flag keeps LVGL from multiplying the pixels again (lv_image_decoder.c:355-361).
 */
readonly class LVGLImage
{
    /** The most pixels a row holds: LVGL keeps a row's bytes in 16 bits (lv_image_dsc.h:101). */
    public const int WIDEST = 16383;

    /** The most rows: LVGL keeps them in 16 bits. */
    public const int TALLEST = 65535;

    public lv_draw_buf_t $header;

    public lv_vector_path_t $path;

    /**
     * @param array{float, float, float, float, float, float} $matrix
     *
     * @throws EngineException When LVGL refuses the header.
     */
    public function __construct(
        public PixelMemory $pixels,
        public array $matrix,
        public int $opacity,
    ) {
        $header = null;
        $result = lv_draw_buf_init($header, $pixels->width, $pixels->height, LV_COLOR_FORMAT_ARGB8888, $pixels->stride, $pixels->address, $pixels->stride * $pixels->height);
        if($result !== LV_RESULT_OK || is_null($header))
        {
            throw new EngineException("LVGL refused a draw buffer header over an image of {$pixels->width}x{$pixels->height}: result {$result}.");
        }
        lv_draw_buf_set_flag($header, LV_IMAGE_FLAGS_PREMULTIPLIED);
        $this->header = $header;
        $this->path = LVGLEngine::made(lv_vector_path_create(LV_VECTOR_PATH_QUALITY_MEDIUM), 'lv_vector_path_create');
        lv_vector_path_append_rectangle($this->path, 0.0, 0.0, (float) $pixels->width, (float) $pixels->height, 0.0, 0.0);
    }

    /**
     * Adds the image to $dsc under $base, the transform from the picture's space to the layer's pixels. Where that
     * makes one pixel of the image one pixel of the layer, it is laid from a whole pixel.
     *
     * @param array{float, float, float, float, float, float} $base
     */
    public function add(lv_draw_vector_dsc_t $dsc, array $base): void
    {
        $total = LVGLCompiler::multiply($base, $this->matrix);
        if(abs($total[0] - 1.0) < 1e-6 && abs($total[1]) < 1e-6 && abs($total[2]) < 1e-6 && abs($total[3] - 1.0) < 1e-6)
        {
            $total = [1.0, 0.0, 0.0, 1.0, floor($total[4] + 0.5), floor($total[5] + 0.5)];
        }
        $image = new lv_draw_image_dsc_t();
        lv_draw_image_dsc_init($image);
        $image->src = $this->header;
        $image->opa = $this->opacity;

        lv_draw_vector_dsc_set_transform($dsc, LVGLCompiler::matrix($total));
        lv_draw_vector_dsc_set_fill_rule($dsc, LV_VECTOR_FILL_NONZERO);
        lv_draw_vector_dsc_set_fill_units($dsc, LV_VECTOR_FILL_UNITS_USER_SPACE_ON_USE);
        lv_draw_vector_dsc_set_fill_image($dsc, $image);
        // an image's alpha is its descriptor's (lv_draw_sw_vector.c:327); the fill's opacity only keeps the path from
        // being skipped (lv_draw_vector.c:987)
        lv_draw_vector_dsc_set_fill_opa($dsc, 255);
        lv_draw_vector_dsc_set_stroke_opa($dsc, 0);
        lv_draw_vector_dsc_set_stroke_width($dsc, 0.0);
        lv_draw_vector_dsc_set_stroke_dash($dsc, null, 0);
        lv_draw_vector_dsc_add_path($dsc, $this->path);
    }
}
