<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

/**
 * The built-in permissions of one API group (docs/design.md PRM-1, PRM-15), which Advanced shows in grey:
 * one line for each holder, or for holders of exactly the same things named together. Nothing in it is a
 * tick box, and no count, All, None or row tick reaches it.
 */
final readonly class BuiltInBlock
{
    /**
     * @param  string  $group  The API group.
     * @param  string  $title  The group's title, which a block with no row of its own is drawn under.
     * @param  list<BuiltInLine>  $lines  Its lines, in the order of the catalogue of relationships.
     */
    public function __construct(
        public string $group,
        public string $title,
        public array $lines,
    ) {}
}
