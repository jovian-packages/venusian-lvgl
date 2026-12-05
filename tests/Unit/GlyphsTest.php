<?php

declare(strict_types=1);

use Jovian\Rendering\LVGL\Engine\LVGLCompiler;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Engines\GlyphCapability;
use Surface\Contracts\Engines\GlyphEngine;
use Surface\Contracts\Engines\Mail\CapabilityMissing;
use Surface\Contracts\Graphics\GlyphReader;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Graphics\PictureReader;
use Surface\Contracts\NutsAndBolts\FillRule;
use Surface\NutsAndBolts\Affine;
use Surface\NutsAndBolts\FormatSpec;
use Surface\NutsAndBolts\LinearGradient;

it('implements GlyphEngine, uses a GlyphReader compiler, and supports runs and masks', function (): void {
    $engine = engine();

    expect($engine)->toBeInstanceOf(GlyphEngine::class)
        ->and($engine->supportsGlyphs(GlyphCapability::RUNS))->toBeTrue()
        ->and($engine->supportsGlyphs(GlyphCapability::MASKS))->toBeTrue()
        ->and(is_subclass_of(LVGLCompiler::class, GlyphReader::class))->toBeTrue()
        ->and(is_subclass_of(LVGLCompiler::class, PictureReader::class))->toBeTrue();
});

it('draws TrueType box and quadratic-arch runs and CFF cubic runs via outlines with solid and gradient paints', function (): void {
    $ttf = writeTempFont(testTrueTypeFont('LvglTTF'), 'ttf');
    $cff = writeTempFont(testCffFont('LvglCFF'), 'otf');
    try {
        configurePhpTypography([$ttf, $cff]);
        $box = typesetRun('A', 'LvglTTF', 100.0);
        $arch = typesetRun('O', 'LvglTTF', 100.0);
        $cubic = typesetRun('B', 'LvglCFF', 100.0);
        $gradient = new LinearGradient(0.0, 0.0, 40.0, 0.0, [[0.0, red()], [0.4, red()], [0.6, blue()], [1.0, blue()]]);

        $frame = lentFrame(FormatSpec::bgra8Premultiplied());
        $response = execute($frame, scene(
            fn (Painter $p) => $p->glyphs($box, $gradient),
            fn (Painter $p) => $p->transform(Affine::translation(40.0, 0.0))->glyphs($arch, red()),
        ));

        // ThorVG 0.15.3 writes an opaque solid vector fill as 254 in 32-bit BGRA (see DrawingTest)
        expect($response->missed)->toBe([])
            ->and(rgba($frame, 8, 50))->toBe([255, 0, 0, 255])
            ->and(rgba($frame, 32, 50))->toBe([0, 0, 255, 255])
            ->and(rgba($frame, 70, 60))->toBe([254, 0, 0, 254])
            ->and(rgba($frame, 70, 10))->toBe([0, 0, 0, 0]);

        $frameCff = lentFrame(FormatSpec::bgra8Premultiplied());
        expect(execute($frameCff, scene(fn (Painter $p) => $p->glyphs($cubic, blue())))->missed)->toBe([])
            ->and(rgba($frameCff, 30, 55))->toBe([0, 0, 254, 254])
            ->and(rgba($frameCff, 30, 5))->toBe([0, 0, 0, 0]);
    } finally {
        @unlink($ttf);
        @unlink($cff);
    }
});

it('honors non-zero and even-odd fill rules on outline runs and leaves out gradients past LV_GRADIENT_MAX_STOPS', function (): void {
    $nz = nestedSquaresRun(FillRule::NON_ZERO, 100.0);
    $eo = nestedSquaresRun(FillRule::EVEN_ODD, 100.0);
    $tooManyStops = [];
    for ($i = 0; $i < LV_GRADIENT_MAX_STOPS + 1; $i++) {
        $tooManyStops[] = [$i / LV_GRADIENT_MAX_STOPS, $i % 2 === 0 ? red() : blue()];
    }
    $many = new LinearGradient(0.0, 0.0, 40.0, 0.0, $tooManyStops);

    $frame = lentFrame(FormatSpec::bgra8Premultiplied());
    $response = execute($frame, scene(
        fn (Painter $p) => $p->glyphs($nz, red()),
        fn (Painter $p) => $p->transform(Affine::translation(50.0, 0.0))->glyphs($eo, blue()),
        fn (Painter $p) => $p->transform(Affine::translation(0.0, 50.0))->glyphs($nz, $many),
    ));

    expect($response->missed)->toBe([Capability::GRADIENT_UNLIMITED_STOPS])
        ->and(rgba($frame, 5, 30))->toBe([254, 0, 0, 254])
        ->and(rgba($frame, 20, 30))->toBe([254, 0, 0, 254])
        ->and(rgba($frame, 55, 30))->toBe([0, 0, 254, 254])
        ->and(rgba($frame, 70, 30))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 5, 80))->toBe([0, 0, 0, 0]);
});

it('draws bitmap-face runs through A8 masks with solid color, partial coverage, interleaved paint order and group opacity', function (): void {
    $solid = bitmapRun(10, 10, left: 0, top: 0);
    $partial = bitmapRun(6, 6, left: 0, top: 0, coverage: 128);

    $root = recorder()->group();
    // Vector fill under mask, then mask, then smaller vector fill on top: verifies exact paint order.
    $root->add(recorder()->record(fn (Painter $p) => $p
        ->fill(box($p, 10.0, 10.0, 30.0, 30.0), blue())
        ->save()->transform(Affine::translation(15.0, 15.0))->glyphs($solid, red())->restore()
        ->fill(box($p, 18.0, 18.0, 22.0, 22.0), white())));
    $root->add(recorder()->record(fn (Painter $p) => $p->transform(Affine::translation(50.0, 10.0))->glyphs($partial, red())));

    $half = recorder()->group()->setOpacity(0.5);
    $half->add(recorder()->record(fn (Painter $p) => $p->transform(Affine::translation(10.0, 50.0))->glyphs($solid, red())));
    $root->add($half);

    $frame = lentFrame(FormatSpec::bgra8Premultiplied());
    $response = execute($frame, $root);
    // pixelAt() widens ARGB8888_PREMULTIPLIED back to straight alpha: full red stays [255, 0, 0, ~128].
    $partialPixel = rgba($frame, 53, 13);
    $halfPixel = rgba($frame, 15, 55);

    expect($response->missed)->toBe([])
        ->and(rgba($frame, 12, 12))->toBe([0, 0, 254, 254])
        ->and(rgba($frame, 16, 16))->toBe([255, 0, 0, 255])
        // LVGL's ThorVG vector fill blends opaque white (254) over the red mask (255, 0, 0, 255) -> (255, 254, 254, 255)
        ->and(rgba($frame, 20, 20))->toBe([255, 254, 254, 255])
        ->and($partialPixel[0])->toBeGreaterThanOrEqual(250)
        ->and($partialPixel[3])->toBeGreaterThanOrEqual(126)->toBeLessThanOrEqual(129)
        ->and($halfPixel[0])->toBeGreaterThanOrEqual(250)
        ->and($halfPixel[3])->toBeGreaterThanOrEqual(126)->toBeLessThanOrEqual(129);
});

it('snaps upright bitmap masks to whole device pixels under fractional translation and respects frame scale', function (): void {
    $run = bitmapRun(4, 4, left: 0, top: 0);
    $root = scene(fn (Painter $p) => $p->transform(Affine::translation(10.3, 20.7))->glyphs($run, red()));

    $f1 = lentFrame(FormatSpec::bgra8Premultiplied(), 100, 100, 1.0);
    expect(execute($f1, $root)->missed)->toBe([])
        ->and(rgba($f1, 10, 21))->toBe([255, 0, 0, 255])
        ->and(rgba($f1, 13, 24))->toBe([255, 0, 0, 255])
        ->and(rgba($f1, 9, 21))->toBe([0, 0, 0, 0])
        ->and(rgba($f1, 14, 21))->toBe([0, 0, 0, 0]);

    $f2 = lentFrame(FormatSpec::bgra8Premultiplied(), 100, 100, 2.0);
    expect(execute($f2, $root)->missed)->toBe([])
        ->and(rgba($f2, 21, 41))->toBe([255, 0, 0, 255])
        ->and(rgba($f2, 28, 48))->toBe([255, 0, 0, 255])
        ->and(rgba($f2, 20, 41))->toBe([0, 0, 0, 0])
        ->and(rgba($f2, 29, 41))->toBe([0, 0, 0, 0]);
});

it('transforms bitmap masks under orthogonal rotation and scaling', function (): void {
    $run = bitmapRun(8, 4, left: 0, top: 0);
    // 90 deg CW around origin then translated to (50, 20) -> occupies (46..49, 20..27).
    $rotated = Affine::translation(50.0, 20.0)->multiply(Affine::rotation(M_PI / 2.0));
    $frame = lentFrame(FormatSpec::bgra8Premultiplied());
    $response = execute($frame, scene(fn (Painter $p) => $p->transform($rotated)->glyphs($run, red())));

    expect($response->missed)->toBe([])
        ->and(rgba($frame, 48, 22))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 48, 26))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 55, 22))->toBe([0, 0, 0, 0]);
});

it('leaves out a bitmap-face run painted with a gradient and reports GlyphCapability::MASKS (proposal 25)', function (): void {
    $mail = new ArrayObject();
    app('signals')->listen('engine.capability.missing.lvgl', function (CapabilityMissing $missing) use ($mail): void {
        $mail->append([$missing->engine, $missing->capability]);
    });

    $run = bitmapRun(10, 10, left: 0, top: 0);
    $grad = new LinearGradient(0.0, 0.0, 10.0, 0.0, [[0.0, red()], [1.0, blue()]]);
    $frame = frame();
    $response = execute($frame, scene(
        fn (Painter $p) => $p->transform(Affine::translation(10.0, 10.0))->glyphs($run, $grad),
        fn (Painter $p) => $p->transform(Affine::translation(40.0, 10.0))->glyphs($run, blue()),
    ));

    expect($response->missed)->toBe([GlyphCapability::MASKS])
        ->and($mail->getArrayCopy())->toBe([['lvgl', GlyphCapability::MASKS]])
        ->and(rgba($frame, 15, 15))->toBe([0, 0, 0, 255])
        ->and(rgba($frame, 45, 15))->toBe([0, 0, 255, 255]);
});

it('leaves out bitmap-face runs under skew or reflection and reports GlyphCapability::MASKS', function (): void {
    $run = bitmapRun(8, 8, left: 0, top: 0);
    $skew = new Affine(1.0, 0.0, 0.5, 1.0, 10.0, 10.0);
    $flip = new Affine(-1.0, 0.0, 0.0, 1.0, 60.0, 10.0);

    $root = recorder()->group();
    $root->add(recorder()->record(fn (Painter $p) => $p->transform($skew)->glyphs($run, red())));
    $flipped = recorder()->group()->setTransform($flip);
    $flipped->add(recorder()->record(fn (Painter $p) => $p->glyphs($run, red())));
    $root->add($flipped);
    $root->add(recorder()->record(fn (Painter $p) => $p->transform(Affine::translation(10.0, 50.0))->glyphs($run, blue())));

    $frame = lentFrame(FormatSpec::bgra8Premultiplied());
    $response = execute($frame, $root);

    expect($response->missed)->toBe([GlyphCapability::MASKS])
        ->and(rgba($frame, 15, 14))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 56, 14))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 14, 54))->toBe([0, 0, 255, 255]);
});

it('supports LAST_DRAW partial redraws, BACKDROP, RGB565 frames and empty whitespace runs with glyph masks', function (): void {
    $run = bitmapRun(8, 8, left: 0, top: 0);
    $root = recorder()->group();
    $holder = recorder()->group()->setTransform(Affine::translation(10.0, 10.0));
    $holder->add(recorder()->record(fn (Painter $p) => $p->glyphs($run, red())));
    $root->add($holder);

    // Default LVGL frame is RGB565.
    $frame = frame();
    held($frame, FrameHolds::NOTHING, list_of($root));
    expect(rgba($frame, 14, 14))->toBe([255, 0, 0, 255]);

    $still = held($frame, FrameHolds::LAST_DRAW, list_of($root));
    expect($still->changed)->toBe([]);

    $holder->setTransform(Affine::translation(40.0, 40.0));
    held($frame, FrameHolds::LAST_DRAW, list_of($root));
    expect(rgba($frame, 14, 14))->toBe([0, 0, 0, 255])
        ->and(rgba($frame, 44, 44))->toBe([255, 0, 0, 255]);

    $over = scene(fn (Painter $p) => $p->transform(Affine::translation(70.0, 10.0))->glyphs($run, blue()));
    held($frame, FrameHolds::BACKDROP, list_of($over));
    expect(rgba($frame, 44, 44))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 74, 14))->toBe([0, 0, 255, 255]);

    $ttf = writeTempFont(testTrueTypeFont('LvglEmptyTTF'), 'ttf');
    try {
        configurePhpTypography([$ttf]);
        $space = typesetRun(' ', 'LvglEmptyTTF', 100.0);
        $emptyFrame = frame();
        expect(execute($emptyFrame, scene(fn (Painter $p) => $p->glyphs($space, red())))->missed)->toBe([])
            ->and(rgba($emptyFrame, 20, 20))->toBe([0, 0, 0, 255]);
    } finally {
        @unlink($ttf);
    }
});

it('keeps the A8 draw buffer header of a glyph mask on the compiled picture across frames and snaps group translations', function (): void {
    $spy = countingRun(bitmapRun(4, 4, left: 0, top: 0));
    $picture = recorder()->record(fn (Painter $p) => $p->glyphs($spy, red()));
    $holder = recorder()->group()->setTransform(Affine::translation(15.7, 25.3));
    $holder->add($picture);
    $root = recorder()->group()->add($holder);

    $frame = lentFrame(FormatSpec::bgra8Premultiplied(), 100, 100, 1.0);
    held($frame, FrameHolds::NOTHING, list_of($root));
    expect($spy->maskCalls)->toBe(1)
        ->and(rgba($frame, 16, 25))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 19, 28))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 15, 25))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 20, 25))->toBe([0, 0, 0, 0]);

    $holder->setTransform(Affine::translation(30.4, 12.6));
    held($frame, FrameHolds::LAST_DRAW, list_of($root));
    expect($spy->maskCalls)->toBe(1)
        ->and(rgba($frame, 30, 13))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 33, 16))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 29, 13))->toBe([0, 0, 0, 0]);

    $holder->setTransform(Affine::translation(50.0, 20.0)->multiply(Affine::rotation(M_PI / 2.0)));
    held($frame, FrameHolds::LAST_DRAW, list_of($root));
    expect($spy->maskCalls)->toBe(1)
        ->and(rgba($frame, 48, 22))->toBe([255, 0, 0, 255]);
});
