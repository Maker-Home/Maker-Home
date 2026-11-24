<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

/**
 * One tick box of a row that stands for several permissions (docs/design.md PRM-1): a cell, under View,
 * Create, Edit or Delete, or an extra tick after the four. A cell holds every permission of the row in
 * that column and on no tick, and a cell with nothing under it is drawn as a
 * grey dash. A tick holds the permissions the catalogue of rows names for it. Nothing in the API is a box:
 * a role, a certification and a key hold the single permissions under it.
 */
final readonly class GridBox
{
    /**
     * @param  string  $name  The column (`view`, `create`, `edit`, `delete`), or the tick's name in the catalogue of rows.
     * @param  string  $label  The column's word, or the tick's label.
     * @param  bool  $tick  Whether it is an extra tick, and not a cell.
     * @param  ?string  $sentence  Its one short sentence; null where it has none.
     * @param  list<SinglePermission>  $permissions  The single permissions under it, in the catalogue's order; none for a dash.
     * @param  ?string  $heading  The small label over the run of ticks this tick starts ("Private details"); null where it starts none.
     */
    public function __construct(
        public string $name,
        public string $label,
        public bool $tick,
        public ?string $sentence,
        public array $permissions,
        public ?string $heading = null,
    ) {}

    /**
     * Whether nothing is under it, so it is drawn as a grey dash.
     */
    public function isEmpty(): bool
    {
        return $this->permissions === [];
    }

    /**
     * The keys under it.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(static fn (SinglePermission $permission): string => $permission->key, $this->permissions);
    }
}
