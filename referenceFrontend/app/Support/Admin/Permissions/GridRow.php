<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

/**
 * One row of an area's card (docs/design.md PRM-1): an API group, or the second row of a group that holds
 * two things an admin gives apart, named by the catalogue of rows. Its four cells, View, Create, Edit and
 * Delete, then its extra ticks in the catalogue's order, and under the last row of a group that has
 * built-in permissions, that group's block of them.
 */
final readonly class GridRow
{
    /**
     * @param  string  $name  The row's name in the catalogue of rows.
     * @param  string  $title  The words a screen shows for it.
     * @param  string  $group  The API group it is of.
     * @param  array{view: GridBox, create: GridBox, edit: GridBox, delete: GridBox}  $cells  The four cells, a dash among them where the row has no such action.
     * @param  list<GridBox>  $ticks  The extra ticks after the four, in the catalogue's order.
     * @param  ?BuiltInBlock  $builtIn  The group's built-in permissions, drawn under the group's last row; null on any other row, or where the group has none.
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $group,
        public array $cells,
        public array $ticks,
        public ?BuiltInBlock $builtIn,
    ) {}

    /**
     * Every box of the row: the four cells, then its extra ticks.
     *
     * @return list<GridBox>
     */
    public function boxes(): array
    {
        return [...array_values($this->cells), ...$this->ticks];
    }

    /**
     * Every single permission of the row, the cells' and the ticks'.
     *
     * @return list<SinglePermission>
     */
    public function permissions(): array
    {
        return array_merge([], ...array_map(static fn (GridBox $box): array => $box->permissions, $this->boxes()));
    }

    /**
     * The single permissions of the four cells, which the tick before the row's name gives.
     *
     * @return list<SinglePermission>
     */
    public function cellPermissions(): array
    {
        return array_merge([], ...array_map(static fn (GridBox $box): array => $box->permissions, array_values($this->cells)));
    }
}
