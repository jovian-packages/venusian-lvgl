<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_matrix_t;
use lv_grad_stop_t;
use lv_vector_path_t;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\NutsAndBolts\Image;
use Surface\Contracts\NutsAndBolts\Paint;
use Surface\Contracts\NutsAndBolts\Matrix;
use Surface\Contracts\Graphics\GlyphReader;
use Surface\Contracts\Graphics\ImageReader;
use Surface\Contracts\NutsAndBolts\Outline;
use Surface\Contracts\NutsAndBolts\FillRule;
use Surface\Contracts\NutsAndBolts\GlyphRun;
use Surface\Contracts\NutsAndBolts\StrokeCap;
use Surface\Contracts\Graphics\PictureReader;
use Surface\NutsAndBolts\FormatSpec;
use Surface\NutsAndBolts\PathMemory;
use Surface\Contracts\NutsAndBolts\SolidPaint;
use Surface\Contracts\NutsAndBolts\StrokeJoin;
use Surface\Contracts\NutsAndBolts\StrokeStyle;
use Surface\Contracts\Engines\GlyphCapability;
use Surface\Contracts\Engines\ImageCapability;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Images\ImageException;
use Surface\Contracts\NutsAndBolts\ImageSampling;
use Surface\Contracts\NutsAndBolts\GradientPaint;
use Surface\Contracts\NutsAndBolts\GradientSpread;

/**
 * Reads one picture into what LVGL's vector descriptor takes: each fill and each stroke is a path made from the
 * outline's memory in one call, with the transform current in the picture and the descriptor settings it needs.
 *
 * A glyph run with outlines is compiled into LVGLItem paths; a run without outlines (bitmap face) painted with a solid
 * color is recorded as an LVGLMask drawn via LV_COLOR_FORMAT_A8 image recoloring, while one painted with a gradient is
 * left out and reported under GlyphCapability::MASKS.
 *
 * An image, or a part of one, is an LVGLImage over its pixels where they lie.
 *
 * What LVGL lacks is left out and named: a clip, with everything drawn under it until the restore of its save; a
 * stroke with a dash offset, or with a miter join whose limit is not a whole number LVGL's setter takes; a fill,
 * stroke or outline glyph run painted with more gradient stops than LVGL holds; a mask-only glyph run painted with a
 * gradient; an image or a part too large for LVGL's image header.
 */
class LVGLCompiler implements PictureReader, GlyphReader, ImageReader
{
    /** @var list<LVGLItem|LVGLImage|LVGLMask> */
    protected array $items = [];

    /** @var array{float, float, float, float, float, float} the transform current in the picture */
    protected array $matrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @var list<array{array{float, float, float, float, float, float}, ?int}> each save open: the transform and the leftOutAt then */
    protected array $saves = [];

    /** The number of saves open when a clip was left out; null while drawing. */
    protected ?int $leftOutAt = null;

    /** @var array<string, EngineCapability> */
    protected array $missed = [];

    /** @var array<string, ImageException> why each image left out had no pixels, by its message */
    protected array $refused = [];

    public static function compile(Picture $picture): LVGLPicture
    {
        $compiler = new static();
        $picture->replay($compiler);

        return new LVGLPicture($compiler->items, $compiler->missed, $compiler->refused);
    }

    public function fill(Outline $outline, Paint $paint, FillRule $rule): void
    {
        if(! is_null($this->leftOutAt))
        {
            return;
        }
        $paint = $this->paint($paint);
        $path = is_null($paint) ? null : self::path($outline);
        if(is_null($path))
        {
            return;
        }
        $this->items[] = new LVGLItem(
            fill: true,
            path: $path,
            matrix: $this->matrix,
            paint: $paint,
            rule: $rule === FillRule::EVEN_ODD ? LV_VECTOR_FILL_EVENODD : LV_VECTOR_FILL_NONZERO,
        );
    }

    public function stroke(Outline $outline, Paint $paint, StrokeStyle $stroke): void
    {
        if(! is_null($this->leftOutAt))
        {
            return;
        }
        // lv_draw_vector_dsc_set_stroke_dash takes no offset, and LVGL hands none to ThorVG (lv_draw_sw_vector.c:250)
        if($stroke->dashes() !== [] && $stroke->dashOffset() != 0.0)
        {
            $this->missed[Capability::STROKE_DASHES->value] = Capability::STROKE_DASHES;

            return;
        }
        // the limit is a uint16_t (lv_draw_vector.c:924, lv_draw_vector_private.h:77); it only shapes a miter join
        $limit = $stroke->miterLimit();
        if($stroke->join() === StrokeJoin::MITER && ($limit != floor($limit) || $limit < 1.0 || $limit > 65535.0))
        {
            $this->missed[Capability::STROKE_MITER_LIMIT->value] = Capability::STROKE_MITER_LIMIT;

            return;
        }
        $paint = $this->paint($paint);
        $path = is_null($paint) ? null : self::path($outline);
        if(is_null($path))
        {
            return;
        }
        $this->items[] = new LVGLItem(
            fill: false,
            path: $path,
            matrix: $this->matrix,
            width: $stroke->width(),
            cap: match ($stroke->cap()) {
                StrokeCap::BUTT => LV_VECTOR_STROKE_CAP_BUTT,
                StrokeCap::ROUND => LV_VECTOR_STROKE_CAP_ROUND,
                StrokeCap::SQUARE => LV_VECTOR_STROKE_CAP_SQUARE,
            },
            join: match ($stroke->join()) {
                StrokeJoin::MITER => LV_VECTOR_STROKE_JOIN_MITER,
                StrokeJoin::ROUND => LV_VECTOR_STROKE_JOIN_ROUND,
                StrokeJoin::BEVEL => LV_VECTOR_STROKE_JOIN_BEVEL,
            },
            // the limit shapes only a miter; for another join LVGL's own default, 4 (lv_draw_vector.c:707), is set,
            // since a path is added with the descriptor's settings as they are (lv_draw_vector.c:977-1007)
            miterLimit: $stroke->join() === StrokeJoin::MITER ? (int) $limit : 4,
            dashes: $stroke->dashes(),
            paint: $paint,
        );
    }

    public function save(): void
    {
        $this->saves[] = [$this->matrix, $this->leftOutAt];
    }

    public function restore(): void
    {
        $saved = array_pop($this->saves);
        if(! is_null($saved))
        {
            [$this->matrix, $this->leftOutAt] = $saved;
        }
    }

    public function transform(Matrix $matrix): void
    {
        $this->matrix = self::multiply($this->matrix, $matrix->toArray());
    }

    /** LVGL's vector descriptor has no clip path: what the clip covers, until its restore, is left out. */
    public function clip(Outline $outline): void
    {
        $this->missed[Capability::CLIP_TO_PATH->value] = Capability::CLIP_TO_PATH;
        $this->leftOutAt ??= count($this->saves);
    }

    public function glyphs(GlyphRun $run, Paint $paint): void
    {
        if(! is_null($this->leftOutAt) || is_null($run->box()))
        {
            return;
        }
        $nonZero = $run->outline(FillRule::NON_ZERO);
        $evenOdd = $run->outline(FillRule::EVEN_ODD);
        if(! is_null($nonZero) || ! is_null($evenOdd))
        {
            $compiled = $this->paint($paint);
            if(is_null($compiled))
            {
                return;
            }
            if(! is_null($nonZero))
            {
                $path = self::pathMemory($nonZero);
                if(! is_null($path))
                {
                    $this->items[] = new LVGLItem(
                        fill: true,
                        path: $path,
                        matrix: $this->matrix,
                        paint: $compiled,
                        rule: LV_VECTOR_FILL_NONZERO,
                    );
                }
            }
            if(! is_null($evenOdd))
            {
                $path = self::pathMemory($evenOdd);
                if(! is_null($path))
                {
                    $this->items[] = new LVGLItem(
                        fill: true,
                        path: $path,
                        matrix: $this->matrix,
                        paint: $compiled,
                        rule: LV_VECTOR_FILL_EVENODD,
                    );
                }
            }

            return;
        }

        if(! $paint instanceof SolidPaint)
        {
            $this->missed[GlyphCapability::MASKS->value] = GlyphCapability::MASKS;

            return;
        }

        $this->items[] = new LVGLMask($run, $this->matrix, self::bytes($paint->components()));
    }

    /**
     * LVGL reads a fill's image one way, so $sampling changes nothing. It reads pixels at 4-byte aligned addresses, and
     * packs rows that are not packed in the image's own memory (lv_draw_sw_vector.c:310-321), so they are not handed to it.
     */
    public function image(Image $image, float $opacity, ?ImageSampling $sampling, ?array $part): void
    {
        if(! is_null($this->leftOutAt))
        {
            return;
        }
        [$width, $height] = is_null($part) ? $image->size() : [$part[2], $part[3]];
        if($width > LVGLImage::WIDEST || $height > LVGLImage::TALLEST)
        {
            $this->missed[ImageCapability::SIZE->value] = ImageCapability::SIZE;

            return;
        }
        $format = FormatSpec::bgra8Premultiplied();
        try
        {
            $pixels = is_null($part) ? $image->pixels($format) : $image->part($part[0], $part[1], $part[2], $part[3], $format);
        }
        catch(ImageException $refused)
        {
            $this->refused[$refused->getMessage()] = $refused;

            return;
        }
        if(is_null($pixels) || $pixels->address % 4 !== 0 || $pixels->stride !== $pixels->width * 4)
        {
            $this->missed[ImageCapability::IMAGES->value] = ImageCapability::IMAGES;

            return;
        }
        $this->items[] = new LVGLImage($pixels, $this->matrix, (int) round($opacity * 255));
    }

    /**
     * $outer applied after $inner: a point goes through $inner, then $outer. Each is a, b, c, d, e, f, with
     * x′ = a·x + c·y + e and y′ = b·x + d·y + f.
     *
     * @param array{float, float, float, float, float, float} $outer
     * @param array{float, float, float, float, float, float} $inner
     * @return array{float, float, float, float, float, float}
     */
    public static function multiply(array $outer, array $inner): array
    {
        [$a, $b, $c, $d, $e, $f] = $outer;
        [$p, $q, $r, $s, $t, $u] = $inner;

        return [
            $a * $p + $c * $q,
            $b * $p + $d * $q,
            $a * $r + $c * $s,
            $b * $r + $d * $s,
            $a * $t + $c * $u + $e,
            $b * $t + $d * $u + $f,
        ];
    }

    /**
     * The transform as LVGL's matrix: its field m[3][3], row-major, takes x′ = m[0][0]·x + m[0][1]·y + m[0][2] and
     * y′ = m[1][0]·x + m[1][1]·y + m[1][2] (lv_matrix.c, lv_matrix_transform_point), so a, b, c, d, e, f is
     * [a, c, e, b, d, f, 0, 0, 1].
     *
     * @param array{float, float, float, float, float, float} $affine
     */
    public static function matrix(array $affine): lv_matrix_t
    {
        [$a, $b, $c, $d, $e, $f] = $affine;
        $matrix = new lv_matrix_t();
        $matrix->m = [$a, $c, $e, $b, $d, $f, 0.0, 0.0, 1.0];

        return $matrix;
    }

    /**
     * A path whose segments are the outline's, appended in one call from the outline's memory; null for an outline with
     * no segment. The PathMemory is held until the call returns, and its owner keeps the memory.
     */
    public static function path(Outline $outline): ?lv_vector_path_t
    {
        return self::pathMemory($outline->memory());
    }

    public static function pathMemory(PathMemory $memory): ?lv_vector_path_t
    {
        if($memory->count === 0 || $memory->segments === 0)
        {
            return null;
        }
        $path = LVGLEngine::made(lv_vector_path_create(LV_VECTOR_PATH_QUALITY_MEDIUM), 'lv_vector_path_create');
        lv_vector_path_append_segments($path, $memory->kinds, $memory->segments, $memory->numbers, $memory->count);

        return $path;
    }

    /**
     * The paint as LVGL takes it; null, and named, for a gradient of more stops than LVGL holds.
     */
    protected function paint(Paint $paint): ?LVGLPaint
    {
        if($paint instanceof SolidPaint)
        {
            return new LVGLPaint(self::bytes($paint->components()));
        }
        /** @var GradientPaint $paint */
        $stops = $paint->stops();
        if(count($stops) > LV_GRADIENT_MAX_STOPS)
        {
            $this->missed[Capability::GRADIENT_UNLIMITED_STOPS->value] = Capability::GRADIENT_UNLIMITED_STOPS;

            return null;
        }

        return new LVGLPaint(
            color: null,
            linear: $paint->kind() === 'linear',
            geometry: $paint->geometry(),
            stops: array_map(static function (array $stop): lv_grad_stop_t {
                [$r, $g, $b, $a] = self::bytes([$stop[1], $stop[2], $stop[3], $stop[4]]);
                $out = new lv_grad_stop_t();
                $out->color = lv_color_make($r, $g, $b);
                $out->opa = $a;
                // LVGL keeps a stop's place as frac / 255 (lv_draw_sw_vector.c:199)
                $out->frac = (int) round($stop[0] * 255);

                return $out;
            }, $stops),
            spread: match ($paint->spread()) {
                GradientSpread::PAD => LV_VECTOR_GRADIENT_SPREAD_PAD,
                GradientSpread::REPEAT => LV_VECTOR_GRADIENT_SPREAD_REPEAT,
                GradientSpread::REFLECT => LV_VECTOR_GRADIENT_SPREAD_REFLECT,
            },
        );
    }

    /**
     * @param array{float, float, float, float} $components
     * @return array{int, int, int, int}
     */
    protected static function bytes(array $components): array
    {
        return array_map(static fn (float $c): int => (int) round($c * 255), $components);
    }
}
