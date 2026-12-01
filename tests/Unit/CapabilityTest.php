<?php

declare(strict_types=1);

use Surface\NutsAndBolts\Color;
use Surface\NutsAndBolts\Stroke;
use Surface\Contracts\Graphics\Painter;
use Surface\NutsAndBolts\LinearGradient;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\NutsAndBolts\StrokeJoin;
use Surface\Contracts\NutsAndBolts\GradientSpread;
use Surface\Contracts\Engines\Mail\CapabilityMissing;

/** Every CapabilityMissing the engine sends from now on. */
function sent(): ArrayObject
{
    $mail = new ArrayObject();
    app('signals')->listen('engine.capability.missing.lvgl', function (CapabilityMissing $missing) use ($mail): void {
        $mail->append([$missing->engine, $missing->capability]);
    });

    return $mail;
}

/** A gradient of $count stops, red to blue, evenly spread. */
function stops(int $count): LinearGradient
{
    $stops = [];
    for ($i = 0; $i < $count; $i++) {
        $stops[] = [$i / ($count - 1), $i < $count / 2 ? red() : blue()];
    }

    return new LinearGradient(0, 0, 100, 0, $stops);
}

it('answers for each capability as LVGL has it', function (): void {
    expect(array_combine(array_column(Capability::cases(), 'value'), array_map(engine()->supports(...), Capability::cases())))->toBe([
        'quadratic-segments' => true,
        'clip-to-path' => false,
        'group-opacity' => true,
        'gradient-spread' => true,
        'stroke-dashes' => true,
        'stroke-miter-limit' => true,
        'gradient-hard-stops' => true,
        'gradient-unlimited-stops' => false,
    ]);
});

it('draws each capability it has and says nothing', function (Closure $draw, int $x, int $y): void {
    $mail = sent();
    $frame = frame();
    $response = execute($frame, scene($draw));

    expect($response->missed)->toBe([])
        ->and($mail->count())->toBe(0)
        ->and(rgba($frame, $x, $y))->toBe([255, 0, 0, 255]);
})->with([
    'a quadratic segment' => [fn (Painter $p) => $p->fill($p->path()->moveTo(20, 0)->lineTo(60, 0)->quadTo(60, 40, 20, 40)->close(), red()), 30, 10],
    'a repeating gradient' => [fn (Painter $p) => $p->fill(box($p, 0, 0, 100, 10), new LinearGradient(0, 0, 20, 0, [[0.0, red()], [0.5, red()], [1.0, blue()]], GradientSpread::REPEAT)), 22, 5],
    'dashes' => [fn (Painter $p) => $p->stroke($p->path()->moveTo(0, 50)->lineTo(100, 50), red(), new Stroke(4.0, dashes: [10.0, 10.0])), 5, 50],
    'a miter limit of 4' => [fn (Painter $p) => $p->stroke($p->path()->moveTo(20, 50)->lineTo(50, 50)->lineTo(50, 80), red(), new Stroke(10.0, join: StrokeJoin::MITER, miterLimit: 4.0)), 53, 46],
    'two stops at one offset' => [fn (Painter $p) => $p->fill(box($p, 0, 0, 100, 10), new LinearGradient(0, 0, 100, 0, [[0.0, red()], [0.5, red()], [0.5, blue()], [1.0, blue()]])), 45, 5],
    'a gradient of 16 stops, as many as LVGL holds' => [fn (Painter $p) => $p->fill(box($p, 0, 0, 100, 10), stops(16)), 10, 5],
]);

it('leaves out what LVGL cannot draw, reports each once, and draws the rest', function (Closure $draw, Capability $capability, int $x, int $y): void {
    $mail = sent();
    $frame = frame();
    $response = execute($frame, scene($draw, fn (Painter $p) => $p->fill(box($p, 80, 80, 95, 95), blue())));

    expect($response->missed)->toBe([$capability])
        ->and($mail->getArrayCopy())->toBe([['lvgl', $capability]])
        ->and(rgba($frame, $x, $y))->toBe([0, 0, 0, 255])
        ->and(rgba($frame, 88, 88))->toBe([0, 0, 255, 255]);
})->with([
    'a clip, until its restore' => [fn (Painter $p) => $p->save()->clip(box($p, 0, 0, 50, 100))->fill(box($p, 0, 0, 100, 10), red())->restore(), Capability::CLIP_TO_PATH, 25, 5],
    'a stroke with a dash offset' => [fn (Painter $p) => $p->stroke($p->path()->moveTo(0, 50)->lineTo(100, 50), red(), new Stroke(4.0, dashes: [10.0, 10.0], dashOffset: 5.0)), Capability::STROKE_DASHES, 15, 50],
    'a miter join limited at 2.5' => [fn (Painter $p) => $p->stroke($p->path()->moveTo(20, 50)->lineTo(50, 50)->lineTo(50, 80), red(), new Stroke(10.0, join: StrokeJoin::MITER, miterLimit: 2.5)), Capability::STROKE_MITER_LIMIT, 35, 50],
    'a gradient of 17 stops' => [fn (Painter $p) => $p->fill(box($p, 0, 0, 100, 10), stops(17)), Capability::GRADIENT_UNLIMITED_STOPS, 10, 5],
]);

it('draws what follows a clip after its restore', function (): void {
    $frame = drawn(scene(fn (Painter $p) => $p
        ->save()
        ->clip(box($p, 0, 0, 50, 100))
        ->fill(box($p, 0, 0, 100, 10), red())
        ->restore()
        ->fill(box($p, 0, 20, 100, 30), blue())));

    expect(rgba($frame, 25, 5))->toBe([0, 0, 0, 255])
        ->and(rgba($frame, 75, 25))->toBe([0, 0, 255, 255]);
});

it('leaves out a group with a clip, with all it holds', function (): void {
    $clipped = recorder()->group()->add(square(20, 20, 20, red()))->setClip(box(recorder(), 0, 0, 100, 100));
    $frame = frame();
    $response = execute($frame, recorder()->group()->add(square(0, 0, 10, blue()))->add($clipped));

    expect($response->missed)->toBe([Capability::CLIP_TO_PATH])
        ->and(rgba($frame, 30, 30))->toBe([0, 0, 0, 255])
        ->and(rgba($frame, 5, 5))->toBe([0, 0, 255, 255]);
});

it('draws a stroke with a round join whatever its miter limit, since the limit shapes only a miter', function (): void {
    $frame = frame();
    $response = execute($frame, scene(fn (Painter $p) => $p->stroke($p->path()->moveTo(20, 50)->lineTo(50, 50)->lineTo(50, 80), red(), new Stroke(10.0, join: StrokeJoin::ROUND, miterLimit: 2.5))));

    expect($response->missed)->toBe([])
        ->and(rgba($frame, 35, 50))->toBe([255, 0, 0, 255]);
});

it('draws a group opacity once over all the group holds, not over each thing in it', function (): void {
    $half = fn (float $x) => recorder()->record(fn (Painter $p) => $p->fill(box($p, $x, 0, $x + 40, 10), red()));
    $faded = recorder()->group()->add($half(0))->add($half(20))->setOpacity(0.5);
    $frame = lentFrame(Surface\NutsAndBolts\FormatSpec::bgra8Straight());
    $response = execute($frame, recorder()->group()->add($faded));

    expect($response->missed)->toBe([])
        ->and(rgba($frame, 10, 5))->toBe(rgba($frame, 30, 5))
        ->and(rgba($frame, 30, 5))->toBe(rgba($frame, 50, 5))
        ->and(rgba($frame, 30, 5)[3])->toBeGreaterThan(120)->toBeLessThan(135)
        ->and(rgba($frame, 80, 5))->toBe([0, 0, 0, 0]);
});

it('sends CapabilityMissing once for each capability, naming the engine', function (): void {
    $mail = sent();
    $clipped = fn () => scene(fn (Painter $p) => $p->clip(box($p, 0, 0, 10, 10))->fill(box($p, 0, 0, 20, 20), red()));
    $frame = frame();
    execute($frame, $clipped());
    execute($frame, $clipped());

    expect($mail->getArrayCopy())->toBe([['lvgl', Capability::CLIP_TO_PATH]]);
});

it('draws a solid color of each channel as the color', function (Color $color, array $expected): void {
    $frame = drawn(scene(fn (Painter $p) => $p->fill(box($p, 10, 10, 90, 90), $color)));

    expect(rgba($frame, 50, 50))->toBe($expected);
})->with([
    'red' => [new Color(1.0, 0.0, 0.0), [255, 0, 0, 255]],
    'green' => [new Color(0.0, 1.0, 0.0), [0, 255, 0, 255]],
    'blue' => [new Color(0.0, 0.0, 1.0), [0, 0, 255, 255]],
]);
