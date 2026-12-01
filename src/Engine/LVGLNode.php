<?php

namespace Jovian\Rendering\LVGL\Engine;

use WeakReference;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Picture;

/**
 * One place in a frame's drawing: a group, or one occurrence of a picture. It holds the transform from its own space
 * to the frame's pixels (the surface's scale and every group transform above it, and a group's own), a group's
 * opacity, and its box in pixels: x0, y0, x1, y1, inclusive, cut to the frame; null when it draws nothing there.
 */
class LVGLNode
{
    /** @var list<LVGLNode> a group's children, in paint order */
    public array $children = [];

    /** @var WeakReference<Group|Picture>|null what the node is for, held weakly; null for a frame's root */
    protected readonly ?WeakReference $of;

    /**
     * @param array{float, float, float, float, float, float} $base
     * @param array{int, int, int, int}|null $box
     */
    public function __construct(
        Group|Picture|null $of,
        public readonly array $base,
        public readonly float $opacity = 1.0,
        public readonly ?LVGLPicture $picture = null,
        public ?array $box = null,
    ) {
        $this->of = is_null($of) ? null : WeakReference::create($of);
    }

    public function isFor(Group|Picture $of): bool
    {
        return $this->of?->get() === $of;
    }

    /**
     * The pixels a box of $x, $y, $width, $height in a space covers under $base, rounded out to whole pixels, one more
     * on each side for the pixels ThorVG anti-aliases at an edge, and cut to $width x $height; null when none is left.
     *
     * @param array{float, float, float, float} $bounds
     * @param array{float, float, float, float, float, float} $base
     * @return array{int, int, int, int}|null
     */
    public static function pixels(array $bounds, array $base, int $width, int $height): ?array
    {
        [$x, $y, $w, $h] = $bounds;
        [$a, $b, $c, $d, $e, $f] = $base;
        $xs = $ys = [];
        foreach([[$x, $y], [$x + $w, $y], [$x, $y + $h], [$x + $w, $y + $h]] as [$px, $py])
        {
            $xs[] = $a * $px + $c * $py + $e;
            $ys[] = $b * $px + $d * $py + $f;
        }
        $x0 = max(0, (int) floor(min($xs)) - 1);
        $y0 = max(0, (int) floor(min($ys)) - 1);
        $x1 = min($width - 1, (int) ceil(max($xs)));
        $y1 = min($height - 1, (int) ceil(max($ys)));

        return $x0 > $x1 || $y0 > $y1 ? null : [$x0, $y0, $x1, $y1];
    }

    /**
     * The union of two boxes; either may be null.
     *
     * @param array{int, int, int, int}|null $one
     * @param array{int, int, int, int}|null $other
     * @return array{int, int, int, int}|null
     */
    public static function union(?array $one, ?array $other): ?array
    {
        if(is_null($one) || is_null($other))
        {
            return $one ?? $other;
        }

        return [min($one[0], $other[0]), min($one[1], $other[1]), max($one[2], $other[2]), max($one[3], $other[3])];
    }
}
