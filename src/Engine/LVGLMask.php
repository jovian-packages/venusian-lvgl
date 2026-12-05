<?php

namespace Jovian\Rendering\LVGL\Engine;

use Surface\Contracts\NutsAndBolts\GlyphRun;

/**
 * One mask-only glyph run of a compiled picture: the run, the transform current in the picture, and the solid color
 * as red, green, blue and alpha bytes, not multiplied by the alpha.
 */
readonly class LVGLMask
{
    /**
     * @param array{float, float, float, float, float, float} $matrix
     * @param array{int, int, int, int} $color
     */
    public function __construct(
        public GlyphRun $run,
        public array $matrix,
        public array $color,
    ) {}

    /**
     * Decomposes the transform from mask pixels (at $scale) to target pixels under $total (run user space -> target
     * pixels) into LVGL's upright or rotated+scaled parameters; returns null when the transform carries skew,
     * reflection or degenerate scaling that lv_draw_image_dsc_t cannot represent.
     *
     * @param array{float, float, float, float, float, float} $total
     * @return array{upright: bool, rotation: int, scaleX: int, scaleY: int}|null
     */
    public static function decompose(array $total, float $scale): ?array
    {
        $ma = $total[0] / $scale;
        $mb = $total[1] / $scale;
        $mc = $total[2] / $scale;
        $md = $total[3] / $scale;

        // LV_SCALE_NONE = 256 (lv_style.h:48), not bound as a PHP constant in ext-lvgl
        if(abs($ma - 1.0) <= 1e-6 && abs($mb) <= 1e-6 && abs($mc) <= 1e-6 && abs($md - 1.0) <= 1e-6)
        {
            return ['upright' => true, 'rotation' => 0, 'scaleX' => 256, 'scaleY' => 256];
        }

        $det = $ma * $md - $mb * $mc;
        if($det <= 1e-9)
        {
            return null;
        }

        $sx = hypot($ma, $mb);
        $sy = hypot($mc, $md);
        $dot = $ma * $mc + $mb * $md;
        if(abs($dot) > 1e-4 * $sx * $sy)
        {
            return null;
        }

        $scaleX = (int) round($sx * 256);
        $scaleY = (int) round($sy * 256);
        if($scaleX < 1 || $scaleY < 1)
        {
            return null;
        }

        $rotation = (int) round(atan2($mb, $ma) * 1800.0 / M_PI) % 3600;
        if($rotation < 0)
        {
            $rotation += 3600;
        }

        return ['upright' => false, 'rotation' => $rotation, 'scaleX' => $scaleX, 'scaleY' => $scaleY];
    }
}
