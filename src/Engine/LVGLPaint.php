<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_grad_stop_t;
use lv_draw_vector_dsc_t;

/**
 * What a fill or a stroke is painted with, as LVGL's vector descriptor takes it: a solid color as red, green, blue and
 * alpha bytes, not multiplied by the alpha; or a gradient's geometry, stops and spread.
 */
readonly class LVGLPaint
{
    /**
     * @param array{int, int, int, int}|null $color the solid color; null for a gradient
     * @param list<float> $geometry linear: x0, y0, x1, y1; radial: cx, cy, radius
     * @param list<lv_grad_stop_t> $stops
     */
    public function __construct(
        public ?array $color,
        public bool $linear = true,
        public array $geometry = [],
        public array $stops = [],
        public int $spread = 0,
    ) {}

    public function fill(lv_draw_vector_dsc_t $dsc): void
    {
        if(! is_null($this->color))
        {
            [$r, $g, $b, $a] = $this->color;
            lv_draw_vector_dsc_set_fill_color($dsc, lv_color_make($r, $g, $b));
            lv_draw_vector_dsc_set_fill_opa($dsc, $a);

            return;
        }
        $g = $this->geometry;
        $this->linear
            ? lv_draw_vector_dsc_set_fill_linear_gradient($dsc, $g[0], $g[1], $g[2], $g[3])
            : lv_draw_vector_dsc_set_fill_radial_gradient($dsc, $g[0], $g[1], $g[2]);
        lv_draw_vector_dsc_set_fill_gradient_color_stops($dsc, $this->stops, count($this->stops));
        lv_draw_vector_dsc_set_fill_gradient_spread($dsc, $this->spread);
        // a gradient's alpha is its stops' (lv_draw_sw_vector.c:336-361); the fill's opacity only keeps the path from
        // being skipped (lv_draw_vector.c:987)
        lv_draw_vector_dsc_set_fill_opa($dsc, 255);
    }

    public function stroke(lv_draw_vector_dsc_t $dsc): void
    {
        if(! is_null($this->color))
        {
            [$r, $g, $b, $a] = $this->color;
            lv_draw_vector_dsc_set_stroke_color($dsc, lv_color_make($r, $g, $b));
            lv_draw_vector_dsc_set_stroke_opa($dsc, $a);

            return;
        }
        $g = $this->geometry;
        $this->linear
            ? lv_draw_vector_dsc_set_stroke_linear_gradient($dsc, $g[0], $g[1], $g[2], $g[3])
            : lv_draw_vector_dsc_set_stroke_radial_gradient($dsc, $g[0], $g[1], $g[2]);
        lv_draw_vector_dsc_set_stroke_gradient_color_stops($dsc, $this->stops, count($this->stops));
        lv_draw_vector_dsc_set_stroke_gradient_spread($dsc, $this->spread);
        lv_draw_vector_dsc_set_stroke_opa($dsc, 255);
    }
}
