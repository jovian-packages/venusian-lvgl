<?php

declare(strict_types=1);

use Surface\Images\Images;
use Surface\NutsAndBolts\Affine;
use Surface\NutsAndBolts\Stroke;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\NutsAndBolts\Image;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Engines\ImageEngine;
use Jovian\Rendering\LVGL\Engine\LVGLBuffer;
use Surface\Contracts\Engines\ImageCapability;
use Surface\Contracts\NutsAndBolts\ImageSampling;
use Surface\Engines\Gfx;
use Surface\Engines\FrameRequest;
use Surface\Contracts\Engines\FrameOutcome;
use Surface\Contracts\Images\ImageException;
use Symfony\Component\Console\Output\OutputInterface;
use Voyager\Contracts\Debug\ExceptionHandler;

/*
| Frames here are the engine's own, in RGB565: what nothing covers reads opaque black. An image's pixels are opaque, or
| clear, so a buffer LVGL calls ARGB8888 holds them as they lie premultiplied.
*/

const RED = [255, 0, 0, 255];
const GREEN = [0, 255, 0, 255];
const BLUE = [0, 0, 255, 255];
const WHITE = [255, 255, 255, 255];
const UNCOVERED = [0, 0, 0, 255];

/** Premultiplied BGRA memory LVGL allocates and frees with its owner, all $rgba; each cell one pixel: x, y and its color. */
function pixels(int $width, int $height, array $rgba, array ...$cells): PixelMemory
{
    $buffer = new LVGLBuffer(lv_draw_buf_create($width, $height, LV_COLOR_FORMAT_ARGB8888, 0));
    static $display = null;
    if (is_null(lv_display_get_default())) {
        $display = lv_display_create(1, 1);
    }
    $canvas = lv_canvas_create(null);
    lv_canvas_set_draw_buf($canvas, $buffer->buffer);
    lv_canvas_fill_bg($canvas, lv_color_make($rgba[0], $rgba[1], $rgba[2]), $rgba[3]);
    foreach ($cells as [$x, $y, $cell]) {
        lv_canvas_set_px($canvas, $x, $y, lv_color_make($cell[0], $cell[1], $cell[2]), $cell[3]);
    }
    lv_obj_delete($canvas);

    return new PixelMemory(lv_draw_buf_goto_xy($buffer->buffer, 0, 0), $width, $height, $width * 4, FormatSpec::bgra8Premultiplied(), $buffer);
}

/** Red and green over blue and white, each $side pixels square. */
function quadrants(int $side = 1): PixelMemory
{
    $cells = [];
    for ($i = 0; $i < 4 * $side * $side; $i++) {
        $x = $i % (2 * $side);
        $y = intdiv($i, 2 * $side);
        $cells[] = [$x, $y, [[RED, GREEN], [BLUE, WHITE]][intdiv($y, $side)][intdiv($x, $side)]];
    }

    return pixels(2 * $side, 2 * $side, RED, ...$cells);
}

/** An image that answers $memory whatever it is asked, and counts how often. */
function answering(int $width, int $height, ?PixelMemory $memory): Image
{
    return new class($width, $height, $memory) implements Image
    {
        public int $asked = 0;

        public function __construct(private readonly int $width, private readonly int $height, private readonly ?PixelMemory $memory) {}

        public function size(): array
        {
            return [$this->width, $this->height];
        }

        public function pixels(FormatSpec ...$formats): ?PixelMemory
        {
            $this->asked++;

            return $this->memory;
        }

        public function part(int $x, int $y, int $width, int $height, FormatSpec ...$formats): ?PixelMemory
        {
            $this->asked++;

            return $this->memory;
        }
    };
}

/** The application's exception handler, which keeps the message of what is reported. */
function handler(): ExceptionHandler
{
    $handler = new class implements ExceptionHandler
    {
        /** @var list<string> */
        public array $reported = [];

        public function report(Throwable $e): void
        {
            $this->reported[] = $e->getMessage();
        }

        public function shouldReport(Throwable $e): bool
        {
            return true;
        }

        public function renderForConsole(OutputInterface $output, Throwable $e): void {}
    };
    app()->registerInstance(ExceptionHandler::class, $handler);

    return $handler;
}

/** An image whose memory cannot be had. */
function refusing(): Image
{
    return new class implements Image
    {
        public function size(): array
        {
            return [10, 10];
        }

        public function pixels(FormatSpec ...$formats): ?PixelMemory
        {
            throw ImageException::noMemory(10, 10);
        }

        public function part(int $x, int $y, int $width, int $height, FormatSpec ...$formats): ?PixelMemory
        {
            throw ImageException::noMemory(10, 10);
        }
    };
}

/** @return array{Frame, list<ImageCapability>} a 100 x 100 frame of $draw, and what it missed */
function pictured(Closure $draw, float $scale = 1.0): array
{
    $frame = frame($scale);

    return [$frame, execute($frame, scene($draw))->missed];
}

it('is an ImageEngine that takes any transform, and neither any size nor both samplings', function (): void {
    expect(engine())->toBeInstanceOf(ImageEngine::class)
        ->and(array_values(array_filter(ImageCapability::cases(), engine()->supportsImages(...))))
        ->toBe([ImageCapability::IMAGES, ImageCapability::TRANSFORMS]);
});

it('draws an image as its own pixels, from a whole pixel, moved between pixels or not', function (float $x, float $y, float $scale, ?ImageSampling $sampling): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->transform(Affine::translation($x / $scale, $y / $scale)->multiply(Affine::scaling(1 / $scale, 1 / $scale)))
        ->image(Images::of(quadrants()), sampling: $sampling), $scale);

    expect($missed)->toBe([])
        ->and(rgba($frame, 10, 20))->toBe(RED)
        ->and(rgba($frame, 11, 20))->toBe(GREEN)
        ->and(rgba($frame, 10, 21))->toBe(BLUE)
        ->and(rgba($frame, 11, 21))->toBe(WHITE)
        ->and(rgba($frame, 9, 20))->toBe(UNCOVERED)
        ->and(rgba($frame, 12, 21))->toBe(UNCOVERED)
        ->and(rgba($frame, 10, 19))->toBe(UNCOVERED)
        ->and(rgba($frame, 10, 22))->toBe(UNCOVERED);
})->with([
    'on a pixel' => [10.0, 20.0, 1.0, null],
    'past a pixel' => [10.4, 20.3, 1.0, null],
    'before a pixel' => [9.6, 19.5, 1.0, null],
    'on a dense frame, scaled back' => [10.4, 19.6, 2.0, null],
    'smooth' => [10.4, 20.3, 1.0, ImageSampling::SMOOTH],
    'nearest' => [10.4, 20.3, 1.0, ImageSampling::NEAREST],
]);

it('covers one drawing unit with one pixel of the image, to its last edge', function (int $side, float $scale): void {
    [$frame] = pictured(fn (Painter $p) => $p->image(Images::of(pixels($side, $side, RED))), $scale);
    $end = (int) ($side * $scale);

    expect(rgba($frame, 1, 1))->toBe(RED)
        ->and(rgba($frame, $end - 1, $end - 1))->toBe(RED)
        ->and(rgba($frame, $end + 1, 1))->toBe(UNCOVERED);
})->with([[10, 2.0], [2, 20.0], [1, 20.0]]);

it('scales, turns, mirrors and shears an image under the transform', function (Affine $transform, array $red, array $green, array $blue, array $none): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p->transform($transform)->image(Images::of(quadrants(10))));

    expect($missed)->toBe([])
        ->and(rgba($frame, ...$red))->toBe(RED)
        ->and(rgba($frame, ...$green))->toBe(GREEN)
        ->and(rgba($frame, ...$blue))->toBe(BLUE)
        ->and(rgba($frame, ...$none))->toBe(UNCOVERED);
})->with([
    'scaled' => [new Affine(2, 0, 0, 2, 50, 50), [60, 60], [80, 60], [60, 80], [40, 60]],
    'scaled down' => [new Affine(0.5, 0, 0, 0.5, 50, 50), [52, 52], [57, 52], [52, 57], [62, 52]],
    'turned a quarter' => [new Affine(0, 2, -2, 0, 50, 50), [40, 60], [40, 80], [20, 60], [60, 60]],
    'mirrored' => [new Affine(-2, 0, 0, 2, 50, 50), [40, 60], [20, 60], [40, 80], [60, 60]],
    'sheared' => [new Affine(2, 0, 1, 2, 20, 50), [35, 60], [55, 60], [45, 80], [22, 80]],
]);

it('draws an image at its opacity, and what follows at its own', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p
        ->image(Images::of(pixels(10, 10, RED)), 0.5)
        ->transform(Affine::translation(20, 0))
        ->image(Images::of(pixels(10, 10, RED)))
        ->fill(box($p, 20, 0, 30, 10), blue()));

    expect(rgba($frame, 5, 5)[0])->toBeGreaterThan(119)->toBeLessThan(137)
        ->and(rgba($frame, 25, 5))->toBe(RED)
        ->and(rgba($frame, 45, 5))->toBe(BLUE);
});

it('draws an image under a group at the group\'s opacity', function (): void {
    $root = scene(fn (Painter $p) => $p->image(Images::of(pixels(10, 10, RED))))->setOpacity(0.5);
    $frame = frame();
    execute($frame, recorder()->group()->add($root));

    expect(rgba($frame, 5, 5)[0])->toBeGreaterThan(119)->toBeLessThan(137);
});

it('blends an image over what is under it by its pixels\' alpha, and keeps the paint order', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p
        ->fill(box($p, 0, 0, 20, 20), blue())
        ->image(Images::of(pixels(10, 1, [0, 0, 0, 0], [0, 0, RED], [1, 0, RED])))
        ->fill(box($p, 1, 0, 2, 1), blue()));

    expect(rgba($frame, 0, 0))->toBe(RED)
        ->and(rgba($frame, 1, 0))->toBe(BLUE)
        ->and(rgba($frame, 5, 0))->toBe(BLUE);
});

it('takes pixels premultiplied as they lie, and multiplies them no more', function (): void {
    $half = pixels(10, 10, [128, 0, 0, 128]);
    [$frame] = pictured(fn (Painter $p) => $p->image(Images::of($half)));

    expect(rgba($frame, 5, 5)[0])->toBeGreaterThan(119)->toBeLessThan(137);
});

it('strokes a path after an image without filling it', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p
        ->image(Images::of(pixels(90, 90, RED)), 0.0)
        ->stroke(box($p, 20, 20, 60, 60), blue(), new Stroke(4.0)));

    expect(rgba($frame, 40, 40))->toBe(UNCOVERED)
        ->and(rgba($frame, 20, 40))->toBe(BLUE);

    [$frame] = pictured(fn (Painter $p) => $p
        ->transform(Affine::translation(50, 50))
        ->image(Images::of(pixels(30, 30, RED)))
        ->transform(Affine::translation(-50, -50))
        ->stroke(box($p, 10, 10, 40, 40), blue(), new Stroke(4.0)));

    expect(rgba($frame, 25, 25))->toBe(UNCOVERED)
        ->and(rgba($frame, 65, 65))->toBe(RED);
});

it('draws an image after a stroke without stroking it', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p
        ->stroke(box($p, 60, 60, 80, 80), blue(), new Stroke(8.0))
        ->transform(Affine::translation(20, 20))
        ->image(Images::of(pixels(20, 20, RED))));

    expect(rgba($frame, 30, 30))->toBe(RED)
        ->and(rgba($frame, 20, 30))->toBe(RED)
        ->and(rgba($frame, 18, 30))->toBe(UNCOVERED);
});

it('draws a part with its first pixel at the origin, and no color of its neighbors', function (): void {
    $memory = pixels(3, 3, GREEN, [1, 1, RED]);
    [$frame, $missed] = pictured(fn (Painter $p) => $p->transform(new Affine(20, 0, 0, 20, 10, 10))->image(Images::of($memory), part: [1, 1, 1, 1]));

    expect($missed)->toBe([])
        ->and(rgba($frame, 10, 10))->toBe(RED)
        ->and(rgba($frame, 29, 29))->toBe(RED)
        ->and(rgba($frame, 9, 20))->toBe(UNCOVERED)
        ->and(rgba($frame, 30, 20))->toBe(UNCOVERED);
});

it('writes nothing into the image', function (): void {
    $memory = quadrants();
    pictured(fn (Painter $p) => $p->transform(Affine::scaling(7, 9))->image(Images::of($memory), 0.5));

    expect(pixelAt($memory, 0, 0))->toBe(RED)
        ->and(pixelAt($memory, 1, 0))->toBe(GREEN)
        ->and(pixelAt($memory, 0, 1))->toBe(BLUE)
        ->and(pixelAt($memory, 1, 1))->toBe(WHITE);
});

it('asks an image for its pixels once, however often its picture is drawn', function (): void {
    $image = answering(10, 10, pixels(10, 10, RED));
    $root = scene(fn (Painter $p) => $p->image($image));
    drawn($root);
    $frame = drawn($root);

    expect($image->asked)->toBe(1)
        ->and(rgba($frame, 5, 5))->toBe(RED);
});

it('lets the pixels go with the picture', function (): void {
    $memory = pixels(10, 10, RED);
    $owner = WeakReference::create($memory->owner);
    pictured(fn (Painter $p) => $p->image(Images::of($memory)));
    unset($memory);

    expect($owner->get())->toBeNull();
});

it('redraws only where an image was and is, in a frame that holds its last draw', function (): void {
    $frame = frame();
    $group = scene(fn (Painter $p) => $p->image(Images::of(quadrants(5))));
    $list = list_of(recorder()->group()->add(square(60, 60, 20, blue()))->add($group));
    held($frame, FrameHolds::NOTHING, $list);
    $group->setTransform(Affine::translation(20.4, 0));
    $response = held($frame, FrameHolds::LAST_DRAW, $list);

    expect($response->changed)->not->toBe([])->not->toBe([[0, 0, 100, 100]])
        ->and(rgba($frame, 2, 2))->toBe(UNCOVERED)
        ->and(rgba($frame, 22, 2))->toBe(RED)
        ->and(rgba($frame, 27, 7))->toBe(WHITE)
        ->and(rgba($frame, 70, 70))->toBe(BLUE);
});

it('leaves out an image it cannot be given as LVGL takes it, and draws the rest', function (Closure $memory): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->image(answering(10, 10, $memory()))
        ->fill(box($p, 20, 0, 30, 10), blue()));

    expect($missed)->toBe([ImageCapability::IMAGES])
        ->and(rgba($frame, 5, 5))->toBe(UNCOVERED)
        ->and(rgba($frame, 25, 5))->toBe(BLUE);
})->with([
    'no pixels' => [fn () => null],
    'at an odd address' => [function () {
        $memory = pixels(11, 10, RED);

        return new PixelMemory($memory->address + 1, 10, 10, 40, $memory->format, $memory->owner);
    }],
    'in rows that are not packed' => [function () {
        $memory = pixels(12, 10, RED);

        return new PixelMemory($memory->address, 10, 10, 48, $memory->format, $memory->owner);
    }],
]);

it('leaves out an image too large for LVGL without asking for its pixels, and draws the rest', function (int $width, int $height): void {
    $image = answering($width, $height, null);
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->image($image)
        ->fill(box($p, 20, 0, 30, 10), blue()));

    expect($missed)->toBe([ImageCapability::SIZE])
        ->and($image->asked)->toBe(0)
        ->and(rgba($frame, 25, 5))->toBe(BLUE);
})->with(['too wide' => [16384, 1], 'too tall' => [1, 65536]]);

it('draws a part of an image too wide for LVGL', function (): void {
    $whole = pixels(16383, 2, RED);
    $wide = new PixelMemory($whole->address, 16384, 1, 16384 * 4, $whole->format, $whole->owner);
    [$frame, $missed] = pictured(fn (Painter $p) => $p->image(Images::of($wide), part: [16200, 0, 50, 1]));

    expect($missed)->toBe([])
        ->and(rgba($frame, 49, 0))->toBe(RED)
        ->and(rgba($frame, 50, 0))->toBe(UNCOVERED);
});

it('draws an image as wide as LVGL takes, under a transform too', function (float $scale, int $last): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p->transform(new Affine($scale, 0, 0, $scale, -16333 * $scale, 0))->image(Images::of(pixels(16383, 2, RED))));

    expect($missed)->toBe([])
        ->and(rgba($frame, 2, 0))->toBe(RED)
        ->and(rgba($frame, $last, 0))->toBe(RED)
        ->and(rgba($frame, $last + 2, 0))->toBe(UNCOVERED);
})->with(['at its size' => [1.0, 49], 'scaled' => [1.5, 74]]);

it('leaves out an image under a clip with what else it covers', function (): void {
    $image = answering(10, 10, null);
    pictured(fn (Painter $p) => $p->clip(box($p, 0, 0, 5, 5))->image($image));

    expect($image->asked)->toBe(0);
});

it('leaves out an image whose pixels cannot be had, draws the rest, and reports it once', function (?array $part): void {
    $handler = handler();
    $frame = frame();
    $draw = fn (Painter $p) => $p->image(refusing(), part: $part)->image(refusing(), part: $part)->fill(box($p, 20, 0, 30, 10), blue());
    $list = list_of(scene($draw));

    foreach ([1, 2] as $_) {
        $response = Gfx::pipeline('lvgl')->draw(new FrameRequest($frame, [$list], [PixelMemory::class]));

        expect($response->outcome)->toBe(FrameOutcome::DRAWN)
            ->and($response->missed)->toBe([])
            ->and(rgba($frame, 5, 5))->toBe(UNCOVERED)
            ->and(rgba($frame, 25, 5))->toBe(BLUE);
    }
    expect($handler->reported)->toBe(['The lvgl engine leaves out an image: There is no memory for an image of 10 by 10 pixels.']);
})->with(['whole' => [null], 'a part' => [[1, 1, 5, 5]]]);
