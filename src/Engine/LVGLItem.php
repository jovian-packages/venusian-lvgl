<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_vector_path_t;
use lv_draw_vector_dsc_t;

/**
 * One fill or stroke of a compiled picture: its path, the transform current in the picture, its paint, and every
 * other setting LVGL's vector descriptor reads for it.
 */
readonly class LVGLItem
{
    /**
     * @param array{float, float, float, float, float, float} $matrix
     * @param list<float> $dashes
     */
    public function __construct(
        public bool $fill,
        public lv_vector_path_t $path,
        public array $matrix,
        public LVGLPaint $paint,
        public int $rule = 0,
        public float $width = 0.0,
        public int $cap = 0,
        public int $join = 0,
        public int $miterLimit = 0,
        public array $dashes = [],
    ) {}

    /**
     * Adds the path to $dsc under $base, the transform from the picture's space to the layer's pixels, with every
     * setting it reads set again: lv_draw_vector_dsc_add_path copies the descriptor's settings as they are
     * (lv_draw_vector.c:977-1007).
     *
     * @param array{float, float, float, float, float, float} $base
     */
    public function add(lv_draw_vector_dsc_t $dsc, array $base): void
    {
        lv_draw_vector_dsc_set_transform($dsc, LVGLCompiler::matrix(LVGLCompiler::multiply($base, $this->matrix)));
        if($this->fill)
        {
            lv_draw_vector_dsc_set_fill_rule($dsc, $this->rule);
            $this->paint->fill($dsc);
            lv_draw_vector_dsc_set_stroke_opa($dsc, 0);
            lv_draw_vector_dsc_set_stroke_width($dsc, 0.0);
            lv_draw_vector_dsc_set_stroke_dash($dsc, null, 0);
        }
        else
        {
            // a gradient or an image left as the fill is painted whatever the fill's opacity (lv_draw_sw_vector.c:336-361)
            lv_draw_vector_dsc_set_fill_color($dsc, lv_color_make(0, 0, 0));
            lv_draw_vector_dsc_set_fill_opa($dsc, 0);
            lv_draw_vector_dsc_set_stroke_width($dsc, $this->width);
            lv_draw_vector_dsc_set_stroke_cap($dsc, $this->cap);
            lv_draw_vector_dsc_set_stroke_join($dsc, $this->join);
            lv_draw_vector_dsc_set_stroke_miter_limit($dsc, $this->miterLimit);
            lv_draw_vector_dsc_set_stroke_dash($dsc, $this->dashes === [] ? null : $this->dashes, count($this->dashes));
            $this->paint->stroke($dsc);
        }
        lv_draw_vector_dsc_add_path($dsc, $this->path);
    }
}
