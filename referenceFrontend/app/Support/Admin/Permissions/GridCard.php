<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

/**
 * One area's card (docs/design.md PRM-1): its rows, in the catalogue's order, the blocks of built-in
 * permissions of its groups that have no row, and the short list "Also" of what has no cell, as the two
 * marks of a frontend's key. Its total is the count of single permissions a role can be given in it, so
 * nothing built in is counted.
 */
final readonly class GridCard
{
    /**
     * @param  string  $area  The area.
     * @param  string  $title  The area's title.
     * @param  list<GridRow>  $rows  Its rows.
     * @param  list<BuiltInBlock>  $blocks  The built-in permissions of its groups with no row, each under its group's title.
     * @param  list<SinglePermission>  $also  What a role can be given in the area that is on no row.
     */
    public function __construct(
        public string $area,
        public string $title,
        public array $rows,
        public array $blocks,
        public array $also,
    ) {}

    /**
     * Every single permission of its rows, which All and None give and take, and the count is of.
     *
     * @return list<SinglePermission>
     */
    public function permissions(): array
    {
        return array_merge([], ...array_map(static fn (GridRow $row): array => $row->permissions(), $this->rows));
    }

    /**
     * How many single permissions a role can be given on its rows.
     */
    public function total(): int
    {
        return count($this->permissions());
    }
}
