<?php

declare(strict_types=1);

use Surface\Engines\Gfx;
use Surface\NutsAndBolts\Color;
use Surface\NutsAndBolts\Affine;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameRequest;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Engines\OffscreenSurface;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Engines\FrameOutcome;
use Surface\Contracts\NutsAndBolts\BitDepth;
use Surface\Contracts\NutsAndBolts\BitOrder;
use Jovian\Rendering\LVGL\Engine\LVGLFrame;
use Jovian\Rendering\LVGL\Engine\LVGLEngine;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\NutsAndBolts\Endianness;
use Surface\Contracts\NutsAndBolts\PixelFormat;

function rgb565(): FormatSpec
{
    return new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B16, endianness: Endianness::LSB);
}

function rgb565High(): FormatSpec
{
    return new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B16, endianness: Endianness::MSB);
}

function gray8(): FormatSpec
{
    return new FormatSpec(PixelFormat::ROW_MAJOR, BitDepth::B8);
}

function mono(): FormatSpec
{
    return new FormatSpec(PixelFormat::MONO_HORIZONTAL, BitDepth::B1);
}

it('is the engine registered as lvgl', function (): void {
    expect(engine()->name())->toBe('lvgl')
        ->and(engine()->gives())->toBe([PixelMemory::class])
        ->and(engine()->takes())->toBe([PixelMemory::class]);
});

it('states the formats LVGL draws correctly, RGB565 first, and 1-bit rows and vertical pages only in memory of its own', function (): void {
    expect(engine()->draws())->toEqual([rgb565(), rgb565High(), gray8(), FormatSpec::bgra8Straight(), FormatSpec::bgra8Premultiplied()])
        ->and(engine()->makes())->toEqual([rgb565(), rgb565High(), gray8(), FormatSpec::bgra8Straight(), FormatSpec::bgra8Premultiplied(), mono(),
            new FormatSpec(PixelFormat::MONO_VERTICAL_PAGE, BitDepth::B1), new FormatSpec(PixelFormat::MONO_VERTICAL_PAGE, BitDepth::B1, bit_order: BitOrder::MSB_FIRST)]);
});

it('makes the memory of a frame of its own outside PHP, so a large frame does not grow PHP memory by its size', function (): void {
    $before = memory_get_usage();
    $frame = engine()->frame(new OffscreenSurface(1920, 1080));
    $grown = memory_get_usage() - $before;

    expect($frame->give(PixelMemory::class)->stride)->toBe(3840)
        ->and($grown)->toBeLessThan(1920 * 1080 * 2);
});

it('makes a frame of its own at the surface size and scale, zero, in the first format makes() answers', function (): void {
    $frame = frame(2.0);
    $memory = $frame->give(PixelMemory::class);

    expect($frame->size())->toBe([100, 100])
        ->and($frame->scale())->toBe(2.0)
        ->and($frame->gives())->toBe([PixelMemory::class])
        ->and([$memory->width, $memory->height, $memory->stride])->toBe([100, 100, 200])
        ->and($memory->format->equals(engine()->makes()[0]))->toBeTrue()
        ->and(rgba($frame, 50, 50))->toBe([0, 0, 0, 255]);
});

it('makes 1-bit frames of its own: LVGL\'s buffer, palette included, stated at its first pixel and LVGL\'s stride', function (): void {
    $frame = engine()->frame(new OffscreenSurface(100, 20, 1.0, [mono()]));
    execute($frame, scene(fn (Painter $p) => $p->fill(box($p, 10, 5, 40, 15), new Color(1.0, 1.0, 1.0))));
    $memory = $frame->give(PixelMemory::class);

    expect($memory->stride)->toBe(13)
        ->and($memory->format->equals(mono()))->toBeTrue()
        ->and(rgba($frame, 20, 10))->toBe([255, 255, 255, 255])
        ->and(rgba($frame, 70, 10))->toBe([0, 0, 0, 255]);
});

it('makes a frame of its own in the format the surface wants, each of the six it makes', function (FormatSpec $format, array $red, array $zero): void {
    $frame = engine()->frame(new OffscreenSurface(100, 100, 1.0, [$format]));
    execute($frame, scene(fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red())));

    expect($frame->give(PixelMemory::class)->format->equals($format))->toBeTrue()
        ->and(rgba($frame, 25, 25))->toBe($red)
        ->and(rgba($frame, 70, 70))->toBe($zero);
})->with([
    'RGB565' => [rgb565(), [255, 0, 0, 255], [0, 0, 0, 255]],
    'RGB565, high byte first' => [rgb565High(), [255, 0, 0, 255], [0, 0, 0, 255]],
    'L8' => [gray8(), [76, 76, 76, 255], [0, 0, 0, 255]],
    'BGRA straight' => [FormatSpec::bgra8Straight(), [254, 0, 0, 254], [0, 0, 0, 0]],
    'BGRA premultiplied' => [FormatSpec::bgra8Premultiplied(), [254, 0, 0, 254], [0, 0, 0, 0]],
    // red's luminance is under I1's threshold, so a red fill is 0 bits, as the zero around it
    '1-bit rows' => [mono(), [0, 0, 0, 255], [0, 0, 0, 255]],
]);

it('makes the first wanted format it makes, and the first of makes() when it makes none of them, never refusing', function (array $wanted, FormatSpec $made): void {
    $frame = engine()->frame(new OffscreenSurface(100, 100, 1.0, $wanted));

    expect($frame->give(PixelMemory::class)->format->equals($made))->toBeTrue();
})->with([
    'one it does not make, then one it makes' => [[FormatSpec::rgba8Premultiplied(), gray8()], gray8()],
    'only one it does not make' => [[FormatSpec::rgba8Straight()], rgb565()],
    'none' => [[], rgb565()],
]);

it('draws into the same memory each time and answers a request whose frame holds nothing with the whole frame', function (): void {
    $frame = frame();
    $address = $frame->give(PixelMemory::class)->address;
    $response = execute($frame, scene(fn (Painter $p) => $p->fill(box($p, 0, 0, 10, 10), red())));

    expect($response->frame)->toBe($frame)
        ->and($response->outcome)->toBe(FrameOutcome::DRAWN)
        ->and($response->changed)->toBe([[0, 0, 100, 100]])
        ->and($response->missed)->toBe([])
        ->and($frame->give(PixelMemory::class)->address)->toBe($address)
        ->and(rgba($frame, 5, 5))->toBe([255, 0, 0, 255]);
});

it('leaves zero where nothing is drawn, in every format, after an earlier draw there', function (FormatSpec $format, array $zero): void {
    $frame = lentFrame($format);
    execute($frame, recorder()->group()->add(square(0, 0, 10, red())));
    $response = held($frame, FrameHolds::NOTHING, list_of(recorder()->group()->add(square(40, 0, 10, blue()))));

    expect($response->changed)->toBe([[0, 0, 100, 100]])
        ->and(rgba($frame, 5, 5))->toBe($zero)
        ->and(rgba($frame, 70, 70))->toBe($zero);
})->with([
    'RGB565' => [rgb565(), [0, 0, 0, 255]],
    'RGB565, high byte first' => [rgb565High(), [0, 0, 0, 255]],
    'L8' => [gray8(), [0, 0, 0, 255]],
    'BGRA straight' => [FormatSpec::bgra8Straight(), [0, 0, 0, 0]],
    'BGRA premultiplied' => [FormatSpec::bgra8Premultiplied(), [0, 0, 0, 0]],
]);

it('draws every paint over what the frame holds when the request says it holds a backdrop, in every format', function (FormatSpec $format, array $red, array $blue): void {
    $frame = lentFrame($format);
    execute($frame, recorder()->group()->add(square(0, 0, 10, red())));
    $response = held($frame, FrameHolds::BACKDROP, list_of(recorder()->group()->add(square(20, 0, 10, blue()))));

    expect($response->changed)->toBe([[0, 0, 100, 100]])
        ->and(rgba($frame, 5, 5))->toBe($red)
        ->and(rgba($frame, 25, 5))->toBe($blue);
})->with([
    'RGB565' => [rgb565(), [255, 0, 0, 255], [0, 0, 255, 255]],
    'RGB565, high byte first' => [rgb565High(), [255, 0, 0, 255], [0, 0, 255, 255]],
    'L8' => [gray8(), [76, 76, 76, 255], [27, 27, 27, 255]],
    'BGRA straight' => [FormatSpec::bgra8Straight(), [254, 0, 0, 254], [0, 0, 254, 254]],
    'BGRA premultiplied' => [FormatSpec::bgra8Premultiplied(), [254, 0, 0, 254], [0, 0, 254, 254]],
]);

it('draws a request whose frame holds its last draw as a whole frame, on a frame never drawn and after a backdrop', function (): void {
    $frame = frame();
    $first = held($frame, FrameHolds::LAST_DRAW, list_of(recorder()->group()->add(square(0, 0, 10, red()))));
    held($frame, FrameHolds::BACKDROP, list_of(recorder()->group()->add(square(50, 50, 10, blue()))));
    $response = held($frame, FrameHolds::LAST_DRAW, list_of(recorder()->group()->add(square(0, 0, 10, red()))));

    expect($first->changed)->toBe([[0, 0, 100, 100]])
        ->and($response->changed)->toBe([[0, 0, 100, 100]])
        ->and(rgba($frame, 5, 5))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 55, 55))->toBe([0, 0, 0, 255]);
});

it('draws each list in order, the first under the rest', function (): void {
    $frame = frame();
    engine()->execute(new FrameRequest($frame, [
        list_of(scene(fn (Painter $p) => $p->fill(box($p, 0, 0, 20, 20), red()))),
        list_of(scene(fn (Painter $p) => $p->fill(box($p, 10, 10, 30, 30), blue()))),
    ]));

    expect(rgba($frame, 5, 5))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 15, 15))->toBe([0, 0, 255, 255]);
});

it('draws under the surface scale, a group transform and a picture transform, each through LVGL\'s matrix', function (float $scale, Closure $root, array $inside, array $outside): void {
    $frame = drawn($root(), $scale);

    expect(rgba($frame, ...$inside))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, ...$outside))->toBe([0, 0, 0, 255]);
})->with([
    'the scale' => [2.0, fn () => recorder()->group()->add(square(0, 0, 10, red())), [15, 15], [25, 25]],
    'a translated group' => [1.0, fn () => recorder()->group()->add(recorder()->group()->add(square(0, 0, 10, red()))->setTransform(Affine::translation(50, 50))), [55, 55], [5, 5]],
    'a rotated picture' => [1.0, fn () => scene(fn (Painter $p) => $p->transform(Affine::rotation(M_PI / 2))->fill(box($p, 10, -60, 30, -40), red())), [50, 20], [20, 50]],
    'a scaled group under the scale' => [2.0, fn () => recorder()->group()->add(recorder()->group()->add(square(0, 0, 10, red()))->setTransform(Affine::scaling(2.0, 2.0))), [35, 35], [45, 45]],
]);

it('refuses a form it does not give', function (): void {
    expect(fn () => frame()->give(stdClass::class))->toThrow(EngineException::class);
});

it('refuses every use once released, and a second release does nothing', function (): void {
    $frame = frame();
    $frame->release();
    $frame->release();

    expect(fn () => $frame->give(PixelMemory::class))->toThrow(EngineException::class, 'released')
        ->and(fn () => execute($frame, scene()))->toThrow(EngineException::class, 'released')
        ->and($frame->size())->toBe([100, 100]);
});

it('keeps the memory alive while a PixelMemory it gave is held, after release', function (): void {
    $frame = drawn(scene(fn (Painter $p) => $p->fill(box($p, 0, 0, 10, 10), red())));
    $memory = $frame->give(PixelMemory::class);
    $frame->release();
    unset($frame);

    expect(pixelAt($memory, 5, 5))->toBe([255, 0, 0, 255]);
});

it('refuses a frame that is not its own class, before drawing anything', function (): void {
    $foreign = new class implements Frame
    {
        public function size(): array
        {
            return [100, 100];
        }

        public function scale(): float
        {
            return 1.0;
        }

        public function gives(): array
        {
            return [];
        }

        public function give(string $form): object
        {
            throw EngineException::formNotGiven($form, []);
        }

        public function release(): void {}
    };

    expect(fn () => engine()->execute(new FrameRequest($foreign, [])))->toThrow(EngineException::class, $foreign::class);
});

it('draws a frame of its own class made by another instance of the engine', function (): void {
    $frame = (new LVGLEngine())->frame(new OffscreenSurface(100, 100));
    execute($frame, scene(fn (Painter $p) => $p->fill(box($p, 0, 0, 10, 10), red())));

    expect($frame)->toBeInstanceOf(LVGLFrame::class)
        ->and(rgba($frame, 5, 5))->toBe([255, 0, 0, 255]);
});

it('draws straight into the memory a surface lends, at the surface scale', function (): void {
    $lent = lentMemory(100, 100, rgb565());
    $frame = engine()->frame(lending(100, 100, 2.0, $lent));
    execute($frame, scene(fn (Painter $p) => $p->fill(box($p, 0, 0, 10, 10), red())));

    expect($frame->scale())->toBe(2.0)
        ->and($frame->give(PixelMemory::class))->toBe($lent)
        ->and(pixelAt($lent, 15, 15))->toBe([255, 0, 0, 255])
        ->and(pixelAt($lent, 25, 25))->toBe([0, 0, 0, 255]);
});

it('takes lent memory whose rows are longer than the width', function (): void {
    $wide = lentMemory(160, 100, rgb565());
    $lent = new PixelMemory($wide->address, 100, 100, $wide->stride, rgb565(), $wide);
    $frame = engine()->frame(lending(100, 100, 1.0, $lent));
    execute($frame, scene(fn (Painter $p) => $p->fill(box($p, 0, 90, 100, 100), red())));

    expect($frame->give(PixelMemory::class)->stride)->toBe(320)
        ->and(pixelAt($wide, 95, 95))->toBe([255, 0, 0, 255])
        ->and(pixelAt($wide, 120, 95))->toBe([0, 0, 0, 255]);
});

it('refuses lent memory of another size, naming both', function (): void {
    expect(fn () => engine()->frame(lending(100, 100, 1.0, lentMemory(80, 100, rgb565()))))
        ->toThrow(EngineException::class, 'The surface is 100x100 and lends memory of 80x100.');
});

it('refuses lent memory LVGL cannot take as a display buffer, before LVGL is handed it', function (int $stride, int $offset, string $message): void {
    $owner = lentMemory(100, 100, rgb565());
    $lent = new PixelMemory($owner->address + $offset, 50, 50, $stride, rgb565(), $owner);

    expect(fn () => engine()->frame(lending(50, 50, 1.0, $lent)))->toThrow(EngineException::class, $message);
})->with([
    'rows shorter than LVGL\'s' => [98, 0, 'LVGL draws rows of 100 bytes for a width of 50; the surface lends a stride of 98.'],
    'an address not a multiple of 4' => [100, 2, 'a non-zero address that is a multiple of 4'],
]);

it('refuses lent memory in a format it does not draw, naming the formats', function (FormatSpec $format): void {
    $owner = lentMemory(100, 100, rgb565());
    $lent = new PixelMemory($owner->address, 100, 100, 200, $format, $owner);

    expect(fn () => engine()->frame(lending(100, 100, 1.0, $lent)))
        ->toThrow(EngineException::class, 'LVGL draws into memory in 16-bit rows, low byte first or 16-bit rows, high byte first or 8-bit rows of gray levels, high bit first or 32-bit rows, BGRA, straight alpha or 32-bit rows, BGRA, premultiplied alpha; the surface lends memory in '.$format->describe().'.');
})->with([
    '1-bit rows, which it makes only' => [mono()],
    'RGBA premultiplied' => [FormatSpec::rgba8Premultiplied()],
]);

it('makes a frame of its own, in the first format wanted, on a surface that lends only another form', function (): void {
    $frame = engine()->frame(lending(100, 100, 1.0, new stdClass(), [stdClass::class], [rgb565()]));

    expect($frame->give(PixelMemory::class)->format->equals(rgb565()))->toBeTrue()
        ->and($frame->give(PixelMemory::class)->width)->toBe(100);
});

it('refuses a size LVGL cannot make', function (): void {
    expect(fn () => engine()->frame(new OffscreenSurface(0, 10)))->toThrow(EngineException::class, 'a 0x10 frame');
});

it('draws through the kernel a request that accepts PixelMemory', function (): void {
    $frame = frame();
    $response = Gfx::pipeline('lvgl')->draw(new FrameRequest($frame, [list_of(scene(fn (Painter $p) => $p->fill(box($p, 0, 0, 10, 10), red())))], [PixelMemory::class]));

    expect($response->outcome)->toBe(FrameOutcome::DRAWN)
        ->and($response->frame)->toBe($frame)
        ->and(rgba($frame, 5, 5))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 50, 50))->toBe([0, 0, 0, 255]);
});

it('lets a frame go when it is dropped without release, after each way of drawing', function (bool $lent): void {
    $frame = $lent ? engine()->frame(lending(100, 100, 1.0, lentMemory(100, 100, rgb565()))) : frame();
    $root = recorder()->group()->add(recorder()->group()->add(square(0, 0, 10, red()))->setOpacity(0.5));
    held($frame, FrameHolds::NOTHING, list_of($root));
    held($frame, FrameHolds::LAST_DRAW, list_of($root));
    held($frame, FrameHolds::BACKDROP, list_of($root));
    $gone = WeakReference::create($frame);
    unset($frame);

    expect($gone->get())->toBeNull();
})->with([
    'its own memory' => [false],
    'lent memory' => [true],
]);
