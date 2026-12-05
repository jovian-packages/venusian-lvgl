<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_draw_buf_t;
use Surface\NutsAndBolts\GlyphMask;
use Surface\Contracts\NutsAndBolts\GlyphRun;
use Surface\Contracts\Typography\MaskDepth;
use Surface\Contracts\Engines\EngineException;

/**
 * One mask-only glyph run of a compiled picture: the run, the transform current in the picture, the solid color as
 * red, green, blue and alpha bytes (not multiplied by the alpha), and the LV_COLOR_FORMAT_A8 draw buffer headers built
 * from the run's coverage mask, kept by frame scale for as long as the picture lives.
 */
class LVGLMask
{
    /** @var array<string, array{GlyphMask, lv_draw_buf_t}|null> kept by frame scale */
    protected array $buffers = [];

    /**
     * @param array{float, float, float, float, float, float} $matrix
     * @param array{int, int, int, int} $color
     */
    public function __construct(
        public readonly GlyphRun $run,
        public readonly array $matrix,
        public readonly array $color,
    ) {}

    /**
     * The kept GlyphMask and its LV_COLOR_FORMAT_A8 lv_draw_buf_t header at $scale; null when the mask covers nothing.
     *
     * @return array{GlyphMask, lv_draw_buf_t}|null
     */
    public function buffer(float $scale): ?array
    {
        $key = sprintf('%.17g', $scale);
        if(array_key_exists($key, $this->buffers))
        {
            return $this->buffers[$key];
        }

        $mask = $this->run->mask($scale, MaskDepth::ONE_BYTE);
        if(is_null($mask) || $mask->width <= 0 || $mask->height <= 0)
        {
            return $this->buffers[$key] = null;
        }

        $header = null;
        $result = lv_draw_buf_init($header, $mask->width, $mask->height, LV_COLOR_FORMAT_A8, $mask->stride, $mask->address, $mask->stride * $mask->height);
        if($result !== LV_RESULT_OK || is_null($header))
        {
            throw new EngineException("LVGL refused an A8 draw buffer header of {$mask->width}x{$mask->height} at stride {$mask->stride}: result {$result}.");
        }

        return $this->buffers[$key] = [$mask, $header];
    }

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

        if(abs($ma - 1.0) <= 1e-6 && abs($mb) <= 1e-6 && abs($mc) <= 1e-6 && abs($md - 1.0) <= 1e-6)
        {
            return ['upright' => true, 'rotation' => 0, 'scaleX' => LV_SCALE_NONE, 'scaleY' => LV_SCALE_NONE];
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

        $scaleX = (int) round($sx * LV_SCALE_NONE);
        $scaleY = (int) round($sy * LV_SCALE_NONE);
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
