<?php

namespace Jovian\Rendering\LVGL\Engine;

use WeakMap;
use WeakReference;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Graphics\SceneReader;
use Surface\Contracts\Engines\GlyphCapability;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Images\ImageException;

/**
 * One request's walk over the lists: a node for each group and each occurrence of a picture, each with the transform
 * from its space to the frame's pixels and its box there. The root carries the surface's scale.
 *
 * It also lists every picture drawn, in paint order, by its place: the list, each group above it and the picture,
 * each by its object and which occurrence of that object it is among its siblings. A place holds the picture weakly,
 * the transform it is drawn under, the opacity of each group above it below 1, and its box. A frame compares two
 * walks' places to find what a request changed.
 *
 * A group with a clip is left out with all it holds: LVGL's vector descriptor has no clip path. A group whose opacity
 * is 0 draws nothing and is left out without a report.
 */
class LVGLWalker implements SceneReader
{
    /** @var array<string, EngineCapability> */
    protected array $missed = [];

    /** @var list<ImageException> */
    protected array $refused = [];

    /** How many groups deep the walk is inside a group that is left out; 0 while drawing. */
    protected int $leftOut = 0;

    /** @var list<LVGLNode> each open node, the root first */
    protected array $open;

    /** @var list<array{string, array<int, int>, list<float>}> for each open node: its place, how often each object was met in it, and the opacities below 1 from the root to it */
    protected array $places;

    /** @var array<string, array{WeakReference<Picture>, array{float, float, float, float, float, float}, list<float>, array{int, int, int, int}|null}> each picture drawn, by its place, in paint order */
    public array $drawn = [];

    public readonly LVGLNode $root;

    /** @param WeakMap<Picture, LVGLPicture> $kept the pictures compiled by earlier walks */
    public function __construct(
        protected readonly WeakMap $kept,
        protected readonly float $scale,
        protected readonly int $width,
        protected readonly int $height,
    ) {
        $this->root = new LVGLNode(null, [$scale, 0.0, 0.0, $scale, 0.0, 0.0]);
        $this->open = [$this->root];
        $this->places = [['', [], []]];
    }

    /** Begins the list at $index of the request: the places of what it holds start with it. */
    public function list(int $index): void
    {
        $this->places = [["L{$index}", [], []]];
    }

    /** @return list<EngineCapability> */
    public function missed(): array
    {
        return array_values($this->missed);
    }

    /** @return list<ImageException> why each image a picture compiled in this walk left out had no pixels */
    public function refused(): array
    {
        return $this->refused;
    }

    public function enter(Group $group): void
    {
        if($this->leftOut > 0 || ! is_null($group->clip()) || $group->opacity() <= 0.0)
        {
            if($this->leftOut === 0 && ! is_null($group->clip()))
            {
                $this->missed[Capability::CLIP_TO_PATH->value] = Capability::CLIP_TO_PATH;
            }
            $this->leftOut++;

            return;
        }
        $parent = $this->open[array_key_last($this->open)];
        $transform = $group->transform();
        $base = is_null($transform) ? $parent->base : LVGLCompiler::multiply($parent->base, $transform->toArray());
        $opacity = min(1.0, $group->opacity());
        $node = new LVGLNode($group, $base, $opacity);
        $parent->children[] = $node;
        $this->open[] = $node;
        $opacities = $this->places[array_key_last($this->places)][2];
        if($opacity < 1.0)
        {
            $opacities[] = $opacity;
        }
        $this->places[] = [$this->meet($group), [], $opacities];
    }

    public function leave(Group $group): void
    {
        if($this->leftOut > 0)
        {
            $this->leftOut--;

            return;
        }
        $node = array_pop($this->open);
        array_pop($this->places);
        $parent = $this->open[array_key_last($this->open)];
        $parent->box = LVGLNode::union($parent->box, $node->box);
    }

    public function picture(Picture $picture): void
    {
        if($this->leftOut > 0)
        {
            return;
        }
        $compiled = $this->kept[$picture] ??= LVGLCompiler::compile($picture);
        $this->missed += $compiled->missed;
        array_push($this->refused, ...$compiled->takeRefused());
        $parent = $this->open[array_key_last($this->open)];
        foreach($compiled->items as $item)
        {
            if($item instanceof LVGLMask && is_null(LVGLMask::decompose(LVGLCompiler::multiply($parent->base, $item->matrix), $this->scale)))
            {
                $this->missed[GlyphCapability::MASKS->value] = GlyphCapability::MASKS;
            }
        }
        $bounds = $picture->bounds();
        $box = is_null($bounds) ? null : LVGLNode::pixels($bounds, $parent->base, $this->width, $this->height);
        $parent->children[] = new LVGLNode($picture, $parent->base, 1.0, $compiled, $box);
        $parent->box = LVGLNode::union($parent->box, $box);
        $this->drawn[$this->meet($picture)] = [WeakReference::create($picture), $parent->base, $this->places[array_key_last($this->places)][2], $box];
    }

    /** The place of $of among the children of the node open now, counting each time the same object is met. */
    protected function meet(Group|Picture $of): string
    {
        $last = array_key_last($this->places);
        $id = spl_object_id($of);
        $occurrence = $this->places[$last][1][$id] = ($this->places[$last][1][$id] ?? -1) + 1;

        return $this->places[$last][0].'/'.$id.':'.$occurrence;
    }
}
