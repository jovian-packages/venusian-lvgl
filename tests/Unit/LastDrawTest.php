<?php

declare(strict_types=1);

use Surface\NutsAndBolts\Color;
use Surface\NutsAndBolts\Affine;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Engines\OffscreenSurface;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\NutsAndBolts\BitDepth;
use Surface\Contracts\NutsAndBolts\Endianness;
use Surface\Contracts\NutsAndBolts\PixelFormat;

/*
| A request whose frame holds its last draw is drawn by redrawing only the areas a change covers. For each kind of change
| the walk compares, the same lists are drawn twice: into a frame that held the last request, told LAST_DRAW, and into a
| new frame, told NOTHING. Pixels are read at points well inside changed and unchanged places, never on an edge, and
| each must be the value written here in both frames.
*/

/**
 * Draws $before() into a frame, changes it with $change, and draws the result into that frame as LAST_DRAW and into a
 * new frame as NOTHING.
 *
 * @param Closure(): list<Group> $before the roots of the lists, made once
 * @param Closure(list<Group>): list<Group> $change the roots after the change
 * @return array{Frame, Frame, list<array{int, int, int, int}>} the frame drawn as LAST_DRAW, the new frame, and the regions the LAST_DRAW request changed
 */
function redrawn(Closure $before, Closure $change): array
{
    $roots = $before();
    $kept = frame();
    held($kept, FrameHolds::NOTHING, ...array_map(list_of(...), $roots));
    $roots = $change($roots);
    $changed = held($kept, FrameHolds::LAST_DRAW, ...array_map(list_of(...), $roots))->changed;
    $new = frame();
    held($new, FrameHolds::NOTHING, ...array_map(list_of(...), $roots));

    return [$kept, $new, $changed];
}

/** @param array<string, array{array{int, int}, array{int, int, int, int}}> $points by name: the point and the pixel expected there */
function samePicture(Frame $kept, Frame $new, array $points): void
{
    foreach ($points as $name => [$at, $pixel]) {
        expect(rgba($kept, ...$at))->toBe($pixel, "{$name}, drawn as LAST_DRAW")
            ->and(rgba($new, ...$at))->toBe($pixel, "{$name}, drawn as NOTHING");
    }
}

function green(): Color
{
    return new Color(0.0, 1.0, 0.0);
}

/** The pixels the tests expect, as LVGL reads them back from the frame's own RGB565 memory: opaque red, blue and green, and zero. */
function pixel(string $name): array
{
    return match ($name) {
        'red' => [255, 0, 0, 255],
        'blue' => [0, 0, 255, 255],
        'green' => [0, 255, 0, 255],
        'none' => [0, 0, 0, 255],
    };
}

it('changes nothing and answers no region when the lists are the same', function (): void {
    [$kept, $new, $changed] = redrawn(
        fn () => [recorder()->group()->add(square(0, 0, 20, red()))],
        fn (array $roots) => $roots,
    );

    expect($changed)->toBe([]);
    samePicture($kept, $new, ['the square' => [[10, 10], pixel('red')], 'outside' => [[50, 50], pixel('none')]]);
});

it('answers regions that hold the old and the new place of a moved picture, and not the whole frame', function (): void {
    $move = recorder()->group()->add(square(0, 0, 20, red()));
    [$kept, $new, $changed] = redrawn(
        fn () => [recorder()->group()->add(square(70, 70, 20, blue()))->add($move)],
        function (array $roots) use ($move) {
            $move->setTransform(Affine::translation(40, 0));

            return $roots;
        },
    );
    $covers = fn (int $x, int $y) => array_filter($changed, fn (array $r) => $x >= $r[0] && $x < $r[0] + $r[2] && $y >= $r[1] && $y < $r[1] + $r[3]) !== [];

    expect($changed)->not->toBe([[0, 0, 100, 100]])
        ->and($covers(10, 10))->toBeTrue()
        ->and($covers(50, 10))->toBeTrue()
        ->and($covers(80, 80))->toBeFalse();
    samePicture($kept, $new, ['the old place' => [[10, 10], pixel('none')], 'the new place' => [[50, 10], pixel('red')], 'unchanged' => [[80, 80], pixel('blue')]]);
});

it('draws a picture added to a group, and removes one taken from it', function (): void {
    $gone = square(40, 0, 20, blue());
    $group = recorder()->group()->add(square(0, 0, 20, red()))->add($gone);
    [$kept, $new] = redrawn(
        fn () => [recorder()->group()->add($group)],
        function (array $roots) use ($group, $gone) {
            $group->remove($gone)->add(square(0, 40, 20, green()));

            return $roots;
        },
    );

    samePicture($kept, $new, ['kept' => [[10, 10], pixel('red')], 'removed' => [[50, 10], pixel('none')], 'added' => [[10, 50], pixel('green')]]);
});

it('reorders two overlapping pictures, which is not the same as removing one', function (): void {
    $red = square(0, 0, 40, red());
    $blue = square(20, 20, 40, blue());
    $group = recorder()->group()->add($red)->add($blue);
    [$kept, $new] = redrawn(
        fn () => [recorder()->group()->add($group)],
        function (array $roots) use ($group, $red, $blue) {
            $group->remove($red)->remove($blue)->add($blue)->add($red);

            return $roots;
        },
    );

    samePicture($kept, $new, ['the overlap' => [[30, 30], pixel('red')], 'blue alone' => [[50, 50], pixel('blue')], 'red alone' => [[10, 10], pixel('red')]]);
});

it('adds, removes and swaps whole lists', function (Closure $change, array $points): void {
    $a = recorder()->group()->add(square(0, 0, 40, red()));
    $b = recorder()->group()->add(square(20, 20, 40, blue()));
    [$kept, $new] = redrawn(fn () => [$a, $b], fn (array $roots) => $change($a, $b));

    samePicture($kept, $new, $points);
})->with([
    'a list added' => [fn (Group $a, Group $b) => [$a, $b, recorder()->group()->add(square(60, 60, 30, green()))], ['the new list' => [[75, 75], pixel('green')], 'the overlap' => [[30, 30], pixel('blue')]]],
    'a list removed' => [fn (Group $a, Group $b) => [$a], ['what the removed list drew' => [[50, 50], pixel('none')], 'the overlap' => [[30, 30], pixel('red')]]],
    'two lists swapped' => [fn (Group $a, Group $b) => [$b, $a], ['the overlap' => [[30, 30], pixel('red')], 'blue alone' => [[50, 50], pixel('blue')]]],
]);

it('moves a group when its transform changes', function (): void {
    $group = recorder()->group()->add(square(0, 0, 20, red()));
    [$kept, $new] = redrawn(
        fn () => [recorder()->group()->add($group)],
        function (array $roots) use ($group) {
            $group->setTransform(Affine::translation(50, 50));

            return $roots;
        },
    );

    samePicture($kept, $new, ['the old place' => [[10, 10], pixel('none')], 'the new place' => [[60, 60], pixel('red')]]);
});

it('draws the same picture into two frames, each from a scene of its own', function (): void {
    $root = recorder()->group()->add(square(0, 0, 20, red()));
    $first = frame();
    $second = frame();
    held($first, FrameHolds::NOTHING, list_of($root));
    held($second, FrameHolds::NOTHING, list_of($root));
    $root->setTransform(Affine::translation(60, 60));
    held($second, FrameHolds::LAST_DRAW, list_of($root));
    $root->setTransform(null);
    held($first, FrameHolds::LAST_DRAW, list_of($root));

    expect(rgba($first, 10, 10))->toBe(pixel('red'))
        ->and(rgba($first, 70, 70))->toBe(pixel('none'))
        ->and(rgba($second, 70, 70))->toBe(pixel('red'))
        ->and(rgba($second, 10, 10))->toBe(pixel('none'));
});

it('draws a group at its new opacity, and back at 1', function (float $from, float $to, array $overlap): void {
    $group = recorder()->group()->add(square(0, 0, 40, red()))->add(square(20, 0, 40, red()))->setOpacity($from);
    [$kept, $new] = redrawn(
        fn () => [recorder()->group()->add(square(70, 0, 20, blue()))->add($group)],
        function (array $roots) use ($group, $to) {
            $group->setOpacity($to);

            return $roots;
        },
    );

    samePicture($kept, $new, ['inside both squares' => [[30, 10], $overlap], 'unchanged' => [[80, 10], pixel('blue')]]);
})->with([
    '1 to 0.5' => [1.0, 0.5, [123, 0, 0, 255]],
    '0.5 to 1' => [0.5, 1.0, pixel('red')],
]);

it('leaves out a group when a clip is set on it, and draws it again when the clip is taken off', function (bool $clipped, array $points): void {
    $group = recorder()->group()->add(square(0, 0, 40, red()));
    if (! $clipped) {
        $group->setClip(box(recorder(), 0, 0, 20, 20));
    }
    [$kept, $new] = redrawn(
        fn () => [recorder()->group()->add(square(70, 70, 20, blue()))->add($group)],
        function (array $roots) use ($group, $clipped) {
            $group->setClip($clipped ? box(recorder(), 0, 0, 20, 20) : null);

            return $roots;
        },
    );

    samePicture($kept, $new, $points);
})->with([
    'a clip set' => [true, ['the group' => [[10, 10], pixel('none')], 'unchanged' => [[80, 80], pixel('blue')]]],
    'a clip taken off' => [false, ['the group' => [[10, 10], pixel('red')], 'unchanged' => [[80, 80], pixel('blue')]]],
]);

it('redraws where a picture moved up or down among its siblings', function (Closure $order, array $points): void {
    $red = square(0, 0, 40, red());
    $blue = square(20, 20, 40, blue());
    $green = square(40, 40, 40, green());
    $group = recorder()->group()->add($red)->add($blue)->add($green);
    [$kept, $new] = redrawn(
        fn () => [recorder()->group()->add($group)],
        function (array $roots) use ($group, $red, $blue, $green, $order) {
            $group->remove($red)->remove($blue)->remove($green);
            foreach ($order($red, $blue, $green) as $picture) {
                $group->add($picture);
            }

            return $roots;
        },
    );

    samePicture($kept, $new, $points);
})->with([
    'the bottom one to the top' => [fn ($r, $b, $g) => [$b, $g, $r], ['red over blue' => [[30, 30], pixel('red')], 'green over blue' => [[50, 50], pixel('green')]]],
    'the top one to the bottom' => [fn ($r, $b, $g) => [$g, $r, $b], ['blue over red' => [[30, 30], pixel('blue')], 'blue over green' => [[50, 50], pixel('blue')]]],
    'the middle one to the top' => [fn ($r, $b, $g) => [$r, $g, $b], ['blue over red' => [[30, 30], pixel('blue')], 'blue over green' => [[50, 50], pixel('blue')], 'green alone' => [[70, 70], pixel('green')]]],
]);

it('redraws a picture moved into another group, and into another list', function (bool $list): void {
    $red = square(20, 20, 40, red());
    $first = recorder()->group()->add($red);
    $second = recorder()->group()->add(square(0, 0, 40, blue()));
    [$kept, $new] = redrawn(
        fn () => $list ? [$first, $second] : [recorder()->group()->add($first)->add($second)],
        function (array $roots) use ($first, $second, $red) {
            $first->remove($red);
            $second->add($red);

            return $roots;
        },
    );

    samePicture($kept, $new, ['red now over blue' => [[30, 30], pixel('red')], 'blue alone' => [[10, 10], pixel('blue')], 'red alone' => [[50, 50], pixel('red')]]);
})->with([
    'another group' => [false],
    'another list' => [true],
]);

it('answers the areas LVGL wrote, a 1-bit frame\'s widened to whole bytes', function (): void {
    $white = new Color(1.0, 1.0, 1.0);
    $move = recorder()->group()->add(square(3, 3, 4, $white));
    $frame = engine()->frame(new OffscreenSurface(64, 16, 1.0, [new FormatSpec(PixelFormat::MONO_HORIZONTAL, BitDepth::B1)]));
    held($frame, FrameHolds::NOTHING, list_of(recorder()->group()->add($move)));
    $move->setTransform(Affine::translation(20, 0));
    $changed = held($frame, FrameHolds::LAST_DRAW, list_of(recorder()->group()->add($move)))->changed;

    expect($changed)->not->toBe([])
        ->and(array_filter($changed, fn (array $r) => $r[0] % 8 !== 0 || $r[2] % 8 !== 0))->toBe([])
        ->and(rgba($frame, 5, 5))->toBe([0, 0, 0, 255])
        ->and(rgba($frame, 25, 5))->toBe([255, 255, 255, 255]);
});

it('redraws an area that reaches the last row from column 0, inside the source, and draws it right', function (): void {
    $move = recorder()->group()->add(square(60, 80, 15, red()));
    [$kept, $new, $changed] = redrawn(
        fn () => [recorder()->group()->add(square(5, 85, 10, blue()))->add($move)],
        function (array $roots) use ($move) {
            $move->setTransform(Affine::translation(10, 5));

            return $roots;
        },
    );

    expect($changed)->not->toBe([[0, 0, 100, 100]]);
    samePicture($kept, $new, ['the old place' => [[62, 82], pixel('none')], 'the new place' => [[80, 92], pixel('red')], 'left of it, in the redrawn rows' => [[10, 90], pixel('blue')]]);
});

it('answers areas for as many as a display holds, LV_INV_BUF_SIZE, and draws whole past it, right either way', function (int $moved, bool $whole): void {
    // each moved picture adds its old and its new box: 16 add 32, as many as LVGL holds, and 17 add 34
    $groups = [];
    $root = recorder()->group();
    for ($i = 0; $i < 17; $i++) {
        $groups[] = $group = recorder()->group()->add(square(($i % 9) * 11, intdiv($i, 9) * 30, 4, red()));
        $root->add($group);
    }
    [$kept, $new, $changed] = redrawn(
        fn () => [$root],
        function (array $roots) use ($groups, $moved) {
            foreach (array_slice($groups, 0, $moved) as $group) {
                $group->setTransform(Affine::translation(0, 12));
            }

            return $roots;
        },
    );

    expect(LV_INV_BUF_SIZE)->toBe(32)
        ->and($changed === [[0, 0, 100, 100]])->toBe($whole);
    samePicture($kept, $new, ['a moved square, where it was' => [[2, 2], pixel('none')], 'a moved square, where it went' => [[2, 14], pixel('red')], 'the 17th square, moved only by 17' => [[79, 32], $moved === 17 ? pixel('none') : pixel('red')]]);
})->with([
    '16 moved, 32 boxes' => [16, false],
    '17 moved, 34 boxes' => [17, true],
]);

it('answers the same list at the same revision with no region and what it missed before', function (): void {
    $root = recorder()->group()
        ->add(square(0, 0, 20, red()))
        ->add(recorder()->group()->add(square(50, 50, 20, blue()))->setClip(box(recorder(), 0, 0, 100, 100)));
    $list = list_of($root);
    $frame = frame();
    $first = held($frame, FrameHolds::NOTHING, $list);
    $again = held($frame, FrameHolds::LAST_DRAW, $list);

    expect($again->changed)->toBe([])
        ->and($again->missed)->toBe($first->missed)
        ->and($again->missed)->toBe([Capability::CLIP_TO_PATH])
        ->and(rgba($frame, 10, 10))->toBe(pixel('red'));
});

it('redraws what changed inside a list it drew, whose revision then differs', function (): void {
    $move = recorder()->group()->add(square(0, 0, 20, red()));
    $list = list_of(recorder()->group()->add($move));
    $frame = frame();
    held($frame, FrameHolds::NOTHING, $list);
    $revision = $list->revision();
    $move->setTransform(Affine::translation(50, 50));
    $changed = held($frame, FrameHolds::LAST_DRAW, $list)->changed;

    expect($list->revision())->not->toBe($revision)
        ->and($changed)->not->toBe([])
        ->and(rgba($frame, 10, 10))->toBe(pixel('none'))
        ->and(rgba($frame, 60, 60))->toBe(pixel('red'));
});

it('draws a new draw list of the same tree as a list it has not drawn, and right', function (): void {
    $root = recorder()->group()->add(square(0, 0, 20, red()));
    $frame = frame();
    held($frame, FrameHolds::NOTHING, list_of($root));
    $response = held($frame, FrameHolds::LAST_DRAW, list_of($root));

    expect($response->changed)->toBe([])
        ->and(rgba($frame, 10, 10))->toBe(pixel('red'))
        ->and(rgba($frame, 50, 50))->toBe(pixel('none'));
});

it('draws a new picture recorded in the place of another', function (): void {
    $group = recorder()->group()->add($old = square(20, 20, 40, red()));
    [$kept, $new] = redrawn(
        fn () => [recorder()->group()->add($group)],
        function (array $roots) use ($group, $old) {
            $group->remove($old)->add(square(20, 20, 40, blue()));

            return $roots;
        },
    );

    samePicture($kept, $new, ['the place' => [[40, 40], pixel('blue')], 'outside' => [[80, 80], pixel('none')]]);
});

it('draws several changes in one request, and a run of requests each drawn as LAST_DRAW', function (): void {
    $a = recorder()->group()->add(square(0, 0, 20, red()));
    $b = recorder()->group()->add(square(40, 40, 20, blue()))->setOpacity(0.5);
    $root = recorder()->group()->add($a)->add($b);
    $kept = frame();
    held($kept, FrameHolds::NOTHING, list_of($root));
    $a->setTransform(Affine::translation(0, 60));
    $b->setOpacity(1.0);
    held($kept, FrameHolds::LAST_DRAW, list_of($root));
    $root->add(recorder()->group()->add(square(70, 0, 20, green())));
    held($kept, FrameHolds::LAST_DRAW, list_of($root));
    $root->remove($b);
    held($kept, FrameHolds::LAST_DRAW, list_of($root));
    $new = frame();
    held($new, FrameHolds::NOTHING, list_of($root));

    samePicture($kept, $new, [
        'the first group, moved' => [[10, 70], pixel('red')],
        'where it was' => [[10, 10], pixel('none')],
        'the second group, gone' => [[50, 50], pixel('none')],
        'the group added' => [[80, 10], pixel('green')],
    ]);
});

it('redraws a moved picture in place in every row format it makes, read in the memory\'s own format', function (FormatSpec $format, array $picture, array $background): void {
    $move = recorder()->group()->add(square(10, 10, 20, white()));
    $frame = engine()->frame(new OffscreenSurface(100, 100, 1.0, [$format]));
    held($frame, FrameHolds::NOTHING, list_of(recorder()->group()->add($move)));
    $move->setTransform(Affine::translation(50, 50));
    $changed = held($frame, FrameHolds::LAST_DRAW, list_of(recorder()->group()->add($move)))->changed;

    expect($changed)->not->toBe([])
        ->and($changed)->not->toBe([[0, 0, 100, 100]])
        ->and(rgba($frame, 20, 20))->toBe($background)
        ->and(rgba($frame, 70, 70))->toBe($picture);
})->with([
    'RGB565' => [new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B16, endianness: Endianness::LSB), [255, 255, 255, 255], [0, 0, 0, 255]],
    'RGB565, high byte first' => [new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B16, endianness: Endianness::MSB), [255, 255, 255, 255], [0, 0, 0, 255]],
    'L8' => [new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B8), [254, 254, 254, 255], [0, 0, 0, 255]],
    'BGRA straight' => [FormatSpec::bgra8Straight(), [254, 254, 254, 254], [0, 0, 0, 0]],
    'BGRA premultiplied' => [FormatSpec::bgra8Premultiplied(), [254, 254, 254, 254], [0, 0, 0, 0]],
    '1-bit rows' => [new FormatSpec(PixelFormat::MONO_HORIZONTAL, BitDepth::B1), [255, 255, 255, 255], [0, 0, 0, 255]],
]);
