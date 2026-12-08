<?php

namespace Jovian\Rendering\LVGL\Engine;

use WeakMap;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameRequest;
use Surface\Engines\FrameResponse;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\GlyphEngine;
use Surface\Contracts\Engines\ImageEngine;
use Surface\Contracts\NutsAndBolts\BitDepth;
use Surface\Contracts\NutsAndBolts\BitOrder;
use Surface\Contracts\Engines\FrameOutcome;
use Surface\Contracts\NutsAndBolts\Endianness;
use Surface\Contracts\NutsAndBolts\PixelFormat;
use Surface\Engines\RenderingEngineAdapter;
use Surface\Contracts\Engines\DrawingSurface;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Images\ImageException;
use Surface\Contracts\Engines\GlyphCapability;
use Surface\Contracts\Engines\ImageCapability;

/**
 * LVGL as an engine. A list's paths are drawn by lv_draw_vector() into a 32-bit buffer of the frame's own, declared
 * ARGB8888, the one layer LVGL's vector drawing is correct on; the same memory is then declared premultiplied by a
 * second header and composited into the frame's memory, in its own format, by LVGL's image blend.
 */
class LVGLEngine extends RenderingEngineAdapter implements GlyphEngine, ImageEngine
{
    /** @var WeakMap<Picture, LVGLPicture> each picture compiled, for as long as the picture lives */
    public readonly WeakMap $kept;

    public function __construct()
    {
        $this->validateInstallation();
        if(! lv_is_initialized())
        {
            lv_init();
        }
        $this->kept = new WeakMap();
    }

    public function name(): string
    {
        return 'lvgl';
    }

    /**
     * LVGL's vector descriptor has no clip path (lv_draw_vector.h), and holds LV_GRADIENT_MAX_STOPS stops of a
     * gradient (lv_draw_vector_private.h:46). A dash offset and a miter limit that is not a whole number are values it
     * cannot set; the stroke that has one is left out and reported under its capability.
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::QUADRATIC_SEGMENTS, Capability::GROUP_OPACITY, Capability::GRADIENT_SPREAD,
            Capability::STROKE_DASHES, Capability::STROKE_MITER_LIMIT, Capability::GRADIENT_HARD_STOPS => true,
            Capability::CLIP_TO_PATH, Capability::GRADIENT_UNLIMITED_STOPS => false,
        };
    }

    /**
     * LVGL draws glyph runs from their outlines as vector paths, and mask-only runs through an LV_COLOR_FORMAT_A8
     * image recolored with the solid paint. A mask-only run painted with a gradient, or transformed with skew or
     * reflection that lv_draw_image_dsc_t cannot represent, is left out and reported under GlyphCapability::MASKS.
     */
    public function supportsGlyphs(GlyphCapability $capability): bool
    {
        return match ($capability) {
            GlyphCapability::RUNS, GlyphCapability::MASKS => true,
        };
    }

    /**
     * LVGL fills a rectangle with an image's pixels under any transform, reading them one way. It keeps a row's bytes
     * in 16 bits (lv_image_dsc.h:101), so an image is at most LVGLImage::WIDEST pixels wide.
     */
    public function supportsImages(ImageCapability $capability): bool
    {
        return match ($capability) {
            ImageCapability::IMAGES, ImageCapability::TRANSFORMS => true,
            ImageCapability::SIZE, ImageCapability::SAMPLING => false,
        };
    }

    public function gives(): array
    {
        return [PixelMemory::class];
    }

    public function takes(): array
    {
        return [PixelMemory::class];
    }

    /** The formats of formats() whose entry says LVGL draws them into lent memory. */
    public function draws(): array
    {
        return array_values(array_map(
            static fn (LVGLFormat $entry): FormatSpec => $entry->spec,
            array_filter(self::formats(), static fn (LVGLFormat $entry): bool => $entry->drawsLent),
        ));
    }

    /** Every format of formats(): LVGL makes each in a buffer of its own. */
    public function makes(): array
    {
        return array_map(static fn (LVGLFormat $entry): FormatSpec => $entry->spec, self::formats());
    }

    /**
     * Each format the engine states. RGB565 first, LVGL's 16-bit format; the rest by what LVGL's composite into each
     * costs. 1-bit rows are drawn only into a buffer of LVGL's own, which holds the palette LVGL keeps 8 bytes before an
     * I1 buffer's pixels. Vertical pages, in both bit orders, are made from that I1 frame by pages, one
     * lv_draw_i1_convert_to_vtiled() call for each 8-row band (lv_draw_utils.c:234-262 writes bit x * 8 + y of a band of
     * height 8: byte x, bit y, one page).
     *
     * @return list<LVGLFormat>
     */
    public static function formats(): array
    {
        return [
            new LVGLFormat(new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B16, endianness: Endianness::LSB), LV_COLOR_FORMAT_RGB565, true),
            new LVGLFormat(new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B16, endianness: Endianness::MSB), LV_COLOR_FORMAT_RGB565_SWAPPED, true),
            new LVGLFormat(new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B8), LV_COLOR_FORMAT_L8, true),
            new LVGLFormat(FormatSpec::bgra8Straight(), LV_COLOR_FORMAT_ARGB8888, true),
            new LVGLFormat(FormatSpec::bgra8Premultiplied(), LV_COLOR_FORMAT_ARGB8888_PREMULTIPLIED, true),
            new LVGLFormat(new FormatSpec(PixelFormat::MONO_HORIZONTAL, BitDepth::B1), LV_COLOR_FORMAT_I1, false),
            new LVGLFormat(new FormatSpec(PixelFormat::MONO_VERTICAL_PAGE, BitDepth::B1), LV_COLOR_FORMAT_I1, false, true),
            new LVGLFormat(new FormatSpec(PixelFormat::MONO_VERTICAL_PAGE, BitDepth::B1, bit_order: BitOrder::MSB_FIRST), LV_COLOR_FORMAT_I1, false, false),
        ];
    }

    /** The entry for $format among $from, compared with equals(); null when it is not there. */
    public static function format(FormatSpec $format, array $from): ?LVGLFormat
    {
        foreach(self::formats() as $entry)
        {
            if($entry->spec->equals($format))
            {
                foreach($from as $stated)
                {
                    if($stated->equals($format))
                    {
                        return $entry;
                    }
                }
            }
        }

        return null;
    }

    /** LVGL's color format for $format among $from; null when it is not there. */
    public static function colorFormat(FormatSpec $format, array $from): ?int
    {
        return self::format($format, $from)?->colorFormat;
    }

    /**
     * A frame in the PixelMemory the surface lends, or, when it lends no PixelMemory, in memory of its own at the
     * surface's size, in the first format the surface wants that makes() names, or the first makes() answers when it
     * wants none of them.
     */
    public function frame(DrawingSurface $surface): LVGLFrame
    {
        [$width, $height] = $surface->size();
        if(in_array(PixelMemory::class, $surface->lends(), true))
        {
            return LVGLFrame::lent($this, $this->lent($surface->lend(PixelMemory::class), $width, $height), $surface->scale());
        }
        $made = $this->makes()[0];
        foreach($surface->formats() as $wanted)
        {
            if(! is_null(self::colorFormat($wanted, $this->makes())))
            {
                $made = $wanted;
                break;
            }
        }

        return LVGLFrame::own($this, $width, $height, $surface->scale(), $made);
    }

    public function execute(FrameRequest $request): FrameResponse
    {
        $frame = $request->frame;
        if(! $frame instanceof LVGLFrame)
        {
            throw new EngineException('The lvgl engine draws only into its own frames; it was handed a '.$frame::class.'.');
        }

        [$changed, $missed] = $frame->draw($request->lists, $request->holds);
        foreach($missed as $capability)
        {
            $this->missed($capability);
        }

        return new FrameResponse($frame, FrameOutcome::DRAWN, $changed, $missed);
    }

    /**
     * Reports each image left out because its pixels could not be had.
     *
     * @param list<ImageException> $refused
     */
    public function reportRefused(array $refused): void
    {
        foreach($refused as $failure)
        {
            $this->report("The lvgl engine leaves out an image: {$failure->getMessage()}", $failure);
        }
    }

    /** @throws EngineException When LVGL made nothing. */
    public static function made(?object $made, string $call): object
    {
        return $made ?? throw new EngineException("LVGL made nothing in {$call}().");
    }

    protected function validateInstallation(): void
    {
        if(! function_exists('lv_vector_path_append_segments') || ! function_exists('lv_obj_set_style_bg_color') || ! property_exists('lv_matrix_t', 'm')
            || ! property_exists('lv_draw_buf_t', 'data_size') || ! defined('LV_GRADIENT_MAX_STOPS') || ! defined('LV_INV_BUF_SIZE') || ! defined('LV_SCALE_NONE')
            || ! function_exists('lv_malloc_zeroed') || ! function_exists('lv_free') || ! function_exists('lv_draw_i1_convert_to_vtiled')
            || ! function_exists('lv_draw_vector_dsc_set_fill_image') || ! function_exists('lv_draw_buf_set_flag') || ! defined('LV_IMAGE_FLAGS_PREMULTIPLIED'))
        {
            throw new EngineException("Missing ext-lvgl with lv_vector_path_append_segments(), lv_obj_set_style_bg_color(), lv_matrix_t::\$m, lv_draw_buf_t::\$data_size, LV_GRADIENT_MAX_STOPS, LV_INV_BUF_SIZE, LV_SCALE_NONE, lv_malloc_zeroed(), lv_free(), lv_draw_i1_convert_to_vtiled(), lv_draw_vector_dsc_set_fill_image(), lv_draw_buf_set_flag() and LV_IMAGE_FLAGS_PREMULTIPLIED: install it using 'pie install php-io-extensions/lvgl'");
        }
    }

    /**
     * The lent memory, refused unless LVGL can draw into it as it is: the surface's size, a format draws() names, rows
     * no shorter than LVGL's for the width (it pads none), at an address that is not 0 and is a multiple of 4, where
     * lv_draw_buf_align puts a buffer (lv_display.c:551-555, lv_draw_buf.c:691-699).
     */
    private function lent(object $memory, int $width, int $height): PixelMemory
    {
        if(! $memory instanceof PixelMemory)
        {
            throw new EngineException('The surface lent a '.$memory::class.' as '.PixelMemory::class.'.');
        }
        if($memory->width !== $width || $memory->height !== $height)
        {
            throw new EngineException("The surface is {$width}x{$height} and lends memory of {$memory->width}x{$memory->height}.");
        }
        $cf = self::colorFormat($memory->format, $this->draws());
        if(is_null($cf))
        {
            $formats = implode(' or ', array_map(static fn (FormatSpec $format): string => $format->describe(), $this->draws()));
            throw new EngineException("LVGL draws into memory in {$formats}; the surface lends memory in {$memory->format->describe()}.");
        }
        $row = lv_draw_buf_width_to_stride($width, $cf);
        if($memory->stride < $row)
        {
            throw new EngineException("LVGL draws rows of {$row} bytes for a width of {$width}; the surface lends a stride of {$memory->stride}.");
        }
        if($memory->address === 0 || $memory->address % 4 !== 0)
        {
            throw new EngineException("LVGL draws into memory at a non-zero address that is a multiple of 4; the surface lends address {$memory->address}.");
        }

        return $memory;
    }
}
