<?php

declare(strict_types=1);

use Surface\NutsAndBolts\Color;
use Surface\NutsAndBolts\Affine;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Engines\OffscreenSurface;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\NutsAndBolts\BitDepth;
use Surface\Contracts\NutsAndBolts\BitOrder;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\NutsAndBolts\PixelFormat;

// The page bytes themselves are proven by the probe recorded in the .okf log; a pixel read through topside's
// PixelMuxer::pixel() is added when the muxer manager is built. These tests assert what LVGL and the frame state.

function pages(BitOrder $order = BitOrder::LSB_FIRST): FormatSpec
{
    return new FormatSpec(PixelFormat::MONO_VERTICAL_PAGE, BitDepth::B1, bit_order: $order);
}

it('makes vertical pages in both bit orders, and draws neither into lent memory', function (): void {
    $made = engine()->makes();

    expect(array_filter($made, fn (FormatSpec $f) => $f->equals(pages())))->toHaveCount(1)
        ->and(array_filter($made, fn (FormatSpec $f) => $f->equals(pages(BitOrder::MSB_FIRST))))->toHaveCount(1)
        ->and(array_filter(engine()->draws(), fn (FormatSpec $f) => $f->pixel_format === PixelFormat::MONO_VERTICAL_PAGE))->toBe([]);
});

it('gives a page buffer of its own: the format wanted, a byte a column of 8 rows, stride the width', function (BitOrder $order): void {
    $frame = engine()->frame(new OffscreenSurface(128, 64, 1.0, [pages($order)]));
    $memory = $frame->give(PixelMemory::class);

    expect($memory->format->equals(pages($order)))->toBeTrue()
        ->and([$memory->width, $memory->height, $memory->stride])->toBe([128, 64, 128])
        ->and($memory->address)->not->toBe(0)
        ->and($frame->give(PixelMemory::class))->toBe($memory);
})->with([
    'low bit first' => [BitOrder::LSB_FIRST],
    'high bit first' => [BitOrder::MSB_FIRST],
]);

it('refuses a width that is not a multiple of 8, as lv_draw_i1_convert_to_vtiled does', function (): void {
    expect(fn () => engine()->frame(new OffscreenSurface(100, 64, 1.0, [pages()])))
        ->toThrow(EngineException::class, 'takes a width that is a multiple of 8 (lv_draw_utils.c:240)');
});

it('answers a whole draw with the whole frame, a height that is not a multiple of 8 included', function (int $height): void {
    $frame = engine()->frame(new OffscreenSurface(128, $height, 1.0, [pages()]));
    $changed = held($frame, FrameHolds::NOTHING, list_of(recorder()->group()->add(square(10, 10, 20, new Color(1.0, 1.0, 1.0)))))->changed;

    expect($changed)->toBe([[0, 0, 128, $height]])
        ->and($frame->give(PixelMemory::class)->height)->toBe($height);
})->with([64, 60]);

it('answers a partial draw with the areas LVGL flushed, grown to whole pages and kept inside the frame', function (int $height, float $y): void {
    $white = new Color(1.0, 1.0, 1.0);
    $move = recorder()->group()->add(square(3, $y, 4, $white));
    $frame = engine()->frame(new OffscreenSurface(128, $height, 1.0, [pages()]));
    held($frame, FrameHolds::NOTHING, list_of(recorder()->group()->add($move)));
    $move->setTransform(Affine::translation(40, 0));
    $changed = held($frame, FrameHolds::LAST_DRAW, list_of(recorder()->group()->add($move)))->changed;

    expect($changed)->not->toBe([])
        ->and($changed)->not->toBe([[0, 0, 128, $height]])
        ->and(array_filter($changed, fn (array $r) => $r[1] % 8 !== 0))->toBe([])
        ->and(array_filter($changed, fn (array $r) => ($r[1] + $r[3]) % 8 !== 0 && $r[1] + $r[3] !== $height))->toBe([])
        ->and(array_filter($changed, fn (array $r) => $r[1] + $r[3] > $height))->toBe([])
        ->and(array_filter($changed, fn (array $r) => $r[0] % 8 !== 0 || $r[2] % 8 !== 0))->toBe([]);
})->with([
    'inside one page' => [64, 9.0],
    'across two pages' => [64, 13.0],
    'in the short last page' => [60, 55.0],
]);

it('answers the same lists at the same revisions with no region', function (): void {
    $frame = engine()->frame(new OffscreenSurface(128, 64, 1.0, [pages()]));
    $list = list_of(recorder()->group()->add(square(10, 10, 20, new Color(1.0, 1.0, 1.0))));
    held($frame, FrameHolds::NOTHING, $list);

    expect(held($frame, FrameHolds::LAST_DRAW, $list)->changed)->toBe([]);
});

it('draws over a backdrop and answers the whole frame', function (): void {
    $frame = engine()->frame(new OffscreenSurface(128, 64, 1.0, [pages()]));

    expect(held($frame, FrameHolds::BACKDROP, list_of(recorder()->group()->add(square(10, 10, 20, new Color(1.0, 1.0, 1.0)))))->changed)
        ->toBe([[0, 0, 128, 64]]);
});

it('refuses every use once released, and keeps a page buffer given alive while it is held', function (): void {
    $frame = engine()->frame(new OffscreenSurface(128, 64, 1.0, [pages()]));
    $memory = $frame->give(PixelMemory::class);
    $frame->release();
    $frame->release();

    expect(fn () => $frame->give(PixelMemory::class))->toThrow(EngineException::class, 'released')
        ->and($memory->address)->not->toBe(0)
        ->and($memory->owner)->not->toBeNull();
});
