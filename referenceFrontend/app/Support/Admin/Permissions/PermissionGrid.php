<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

use Psr\Log\LoggerInterface;

/**
 * The permissions as every screen that shows or sets them draws them (docs/design.md PRM-1, PRM-3, PRM-15),
 * read from the catalogues the server generates, as plain arrays in the shapes the generated client gives
 * them: the permissions (`listPermissions`, by key), the rows (`PermissionRows::rows()`), the holders of
 * built-in permissions with their titles (`Relationship::title()` and `BuiltInHolder::title()`, by name), the
 * API's tags with each one's area and title (`ApiTags::tags()`), and the areas in order with each one's title
 * (`Area::title()`).
 *
 * From them it builds, in the catalogues' order and no other: a card for each area that has anything to
 * draw; in a card its rows; in a row its four cells, each holding every permission of the row with that
 * column and on no tick, and its extra ticks; under the last row of each group that
 * has built-in permissions, the block of them, and at the foot of the card a block for each group that has
 * them and no row; and the list "Also" of what a role can be given in the area on no row. All permissions,
 * the one permission of no resource, stands apart. Every word it hands a screen is the catalogues'.
 *
 * A permission whose entry is not as the contract writes one, a row's permission or tick the catalogue of
 * permissions does not place there, a row of an area it does not know, and a holder with no title are left
 * out and logged, never drawn by a guess.
 *
 *     $grid = PermissionGrid::read($permissions, $rows, $relationships, $tags, $areas, $log);
 *     foreach ($grid->cards() as $card) { ... $grid->countLine($card, $given) ... }
 */
final readonly class PermissionGrid
{
    /** The four columns of a row, in order, with the word a screen shows over each. */
    public const array COLUMNS = ['view' => 'View', 'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete'];

    /**
     * @param  list<GridCard>  $cards  The cards, in the areas' order.
     * @param  array<string, SinglePermission>  $known  Every permission a screen can draw, built in or not, by key.
     * @param  ?SinglePermission  $all  All permissions; null where the catalogue has none.
     * @param  array<string, string>  $areas  Each area's title, by the area, in order.
     */
    private function __construct(
        private array $cards,
        private array $known,
        private ?SinglePermission $all,
        private array $areas,
    ) {}

    /**
     * Read the catalogues.
     *
     * @param  array<array-key, mixed>  $permissions  Each permission's entry, as `listPermissions` answers it, by its key.
     * @param  array<array-key, mixed>  $rows  `PermissionRows::rows()`: each row, in the order a screen draws them.
     * @param  array<array-key, mixed>  $relationships  Each holder of a built-in permission (a relationship, or a built-in holder such as good standing), with its `title`, by its name.
     * @param  array<array-key, mixed>  $tags  `ApiTags::tags()`: each tag with its `name`, `area` and `title`.
     * @param  array<string, string>  $areas  Each area's title, by the area, in the catalogue's order.
     * @param  LoggerInterface  $log  Where what is left out is logged.
     */
    public static function read(array $permissions, array $rows, array $relationships, array $tags, array $areas, LoggerInterface $log): self
    {
        $entries = [];
        $known = [];
        $all = null;
        foreach ($permissions as $key => $entry) {
            $single = is_string($key) && is_array($entry) ? self::single($key, $entry) : null;
            if ($single === null) {
                $log->warning('A permission of the catalogue is left out of the permissions screens: its entry is not as the contract writes one', ['permission' => (string) $key]);

                continue;
            }
            /** @var array<array-key, mixed> $entry */
            $entries[$key] = $entry;
            $known[$key] = $single;
            if (! isset($entry['resource']) && ! isset($entry['action'])) {
                $all ??= $single;
            }
        }
        $titles = self::titles($tags);
        $blocks = self::blocks($entries, $known, $relationships, $titles, $log);
        $built = self::rows($rows, $entries, $known, $areas, $log);
        $lastOfGroup = [];
        foreach ($built as $place => $row) {
            $lastOfGroup[$row['group']] = $place;
        }
        $cards = [];
        foreach ($areas as $area => $title) {
            $cardRows = [];
            foreach ($built as $place => $row) {
                if ($row['area'] === $area) {
                    $block = $lastOfGroup[$row['group']] === $place ? ($blocks[$row['group']] ?? null) : null;
                    $cardRows[] = new GridRow($row['name'], $row['title'], $row['group'], $row['cells'], $row['ticks'], $block);
                }
            }
            $apart = [];
            foreach ($blocks as $group => $block) {
                if (! isset($lastOfGroup[$group]) && ($titles[$group]['area'] ?? null) === $area) {
                    $apart[] = $block;
                }
            }
            $also = [];
            foreach ($entries as $key => $entry) {
                if ($known[$key]->area === $area && isset($entry['resource']) && ! isset($entry['action']) && ! isset($entry['row']) && ($entry['builtIn'] ?? false) !== true) {
                    $also[] = $known[$key];
                }
            }
            if ($cardRows !== [] || $apart !== [] || $also !== []) {
                $cards[] = new GridCard($area, $title, $cardRows, $apart, $also);
            }
        }

        return new self($cards, $known, $all, $areas);
    }

    /**
     * The cards, in the areas' order.
     *
     * @return list<GridCard>
     */
    public function cards(): array
    {
        return $this->cards;
    }

    /**
     * All permissions: everything, and anything added later; null where the catalogue has none.
     */
    public function allPermissions(): ?SinglePermission
    {
        return $this->all;
    }

    /**
     * The key of every permission a role can be given that the screen draws, All permissions first where
     * the catalogue has it, then each card's rows and its "Also"; nothing built in.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = $this->all === null ? [] : [$this->all->key];
        foreach ($this->cards as $card) {
            foreach ([...$card->permissions(), ...$card->also] as $permission) {
                $keys[] = $permission->key;
            }
        }

        return $keys;
    }

    /**
     * One permission by its key; null for a key the catalogue does not hold.
     *
     * @param  string  $key  The key.
     */
    public function permission(string $key): ?SinglePermission
    {
        return $this->known[$key] ?? null;
    }

    /**
     * How much of a box a list of permissions gives: all of it, some or none.
     *
     * @param  GridBox  $box  The cell or the tick.
     * @param  list<string>  $keys  The permissions given.
     */
    public function givenOf(GridBox $box, array $keys): Given
    {
        return self::given($box->permissions, $keys);
    }

    /**
     * How much of a row's four cells a list of permissions gives, which the tick before its name shows; a
     * row whose cells are all dashes reads from its ticks.
     *
     * @param  GridRow  $row  The row.
     * @param  list<string>  $keys  The permissions given.
     */
    public function givenOfRow(GridRow $row, array $keys): Given
    {
        $cells = $row->cellPermissions();

        return self::given($cells === [] ? $row->permissions() : $cells, $keys);
    }

    /**
     * How many of a card's single permissions a list gives; built-in permissions are in no count.
     *
     * @param  GridCard  $card  The card.
     * @param  list<string>  $keys  The permissions given.
     */
    public function countOf(GridCard $card, array $keys): int
    {
        $given = array_flip($keys);

        return count(array_filter($card->permissions(), static fn (SinglePermission $permission): bool => isset($given[$permission->key])));
    }

    /**
     * A card's count as its band reads it: "65 of 71".
     *
     * @param  GridCard  $card  The card.
     * @param  list<string>  $keys  The permissions given.
     */
    public function countLine(GridCard $card, array $keys): string
    {
        return $this->countOf($card, $keys).' of '.$card->total();
    }

    /**
     * Each area's count of a list of permissions, as the list of roles shows it: "65 of 71", by the area.
     *
     * @param  list<string>  $keys  The permissions given.
     * @return array<string, string>
     */
    public function counts(array $keys): array
    {
        $counts = [];
        foreach ($this->cards as $card) {
            $counts[$card->area] = $this->countLine($card, $keys);
        }

        return $counts;
    }

    /**
     * A list of permissions grouped by area, row and single permission, as a review of a change lists what
     * is gained or lost: each area that holds any of them, in order, with its rows that do, each with the
     * single permissions of it given, and the ones of the area on no row (All permissions, and "Also").
     * A key the catalogue does not hold is left out.
     *
     * @param  list<string>  $keys  The permissions.
     * @return list<array{area: string, title: string, rows: list<array{row: GridRow, permissions: list<SinglePermission>}>, apart: list<SinglePermission>}>
     */
    public function grouped(array $keys): array
    {
        $given = array_flip($keys);
        $onRows = [];
        $grouped = [];
        foreach ($this->areas as $area => $title) {
            $rows = [];
            foreach ($this->cards as $card) {
                if ($card->area !== $area) {
                    continue;
                }
                foreach ($card->rows as $row) {
                    $held = array_values(array_filter($row->permissions(), static fn (SinglePermission $permission): bool => isset($given[$permission->key])));
                    foreach ($held as $permission) {
                        $onRows[$permission->key] = true;
                    }
                    if ($held !== []) {
                        $rows[] = ['row' => $row, 'permissions' => $held];
                    }
                }
            }
            $apart = [];
            foreach ($keys as $key) {
                $permission = $this->known[$key] ?? null;
                if ($permission !== null && $permission->area === $area && ! isset($onRows[$key])) {
                    $apart[] = $permission;
                }
            }
            if ($rows !== [] || $apart !== []) {
                $grouped[] = ['area' => $area, 'title' => $title, 'rows' => $rows, 'apart' => $apart];
            }
        }

        return $grouped;
    }

    /**
     * The keys a holding limited to one record of a type can carry: what a certification within an area,
     * or within a course, gives.
     *
     * @param  string  $type  The type of record, as the catalogue names it (`area`, `course`, `mailingList`).
     * @return list<string>
     */
    public function limitedTo(string $type): array
    {
        return array_values(array_map(
            static fn (SinglePermission $permission): string => $permission->key,
            array_filter($this->known, static fn (SinglePermission $permission): bool => $permission->mayBeLimitedTo($type)),
        ));
    }

    /**
     * How much of a list of single permissions a list of keys gives.
     *
     * @param  list<SinglePermission>  $permissions  The permissions under a box or a row.
     * @param  list<string>  $keys  The permissions given.
     */
    private static function given(array $permissions, array $keys): Given
    {
        $given = array_flip($keys);

        return Given::of(count(array_filter($permissions, static fn (SinglePermission $permission): bool => isset($given[$permission->key]))), count($permissions));
    }

    /**
     * A permission from its entry; null where the entry lacks its area or its words.
     *
     * @param  string  $key  The key.
     * @param  array<array-key, mixed>  $entry  Its entry in the catalogue.
     */
    private static function single(string $key, array $entry): ?SinglePermission
    {
        $area = self::text($entry, 'area');
        $words = self::text($entry, 'words');
        if ($area === null || $words === null) {
            return null;
        }
        $limits = is_array($entry['mayBeLimitedTo'] ?? null) ? array_values(array_filter($entry['mayBeLimitedTo'], is_string(...))) : [];

        return new SinglePermission($key, $area, $words, self::text($entry, 'sentence'), ($entry['readsPersonalData'] ?? false) === true, $limits);
    }

    /**
     * Each tag's area and title, by its name.
     *
     * @param  array<array-key, mixed>  $tags  The contract's tags.
     * @return array<string, array{area: string, title: string}>
     */
    private static function titles(array $tags): array
    {
        $titles = [];
        foreach ($tags as $tag) {
            if (! is_array($tag)) {
                continue;
            }
            $name = self::text($tag, 'name');
            $area = self::text($tag, 'area');
            $title = self::text($tag, 'title');
            if ($name !== null && $area !== null && $title !== null) {
                $titles[$name] = ['area' => $area, 'title' => $title];
            }
        }

        return $titles;
    }

    /**
     * The rows, each with its four cells and its ticks, in the catalogue's order. A row of an area not
     * known, a tick's permission the catalogue of permissions does not place on that tick, and a
     * permission placed on a row or a tick the catalogue of rows does not draw are left out and logged.
     *
     * @param  array<array-key, mixed>  $rows  The catalogue of rows.
     * @param  array<string, array<array-key, mixed>>  $entries  Each known permission's entry, by key.
     * @param  array<string, SinglePermission>  $known  Each known permission, by key.
     * @param  array<string, string>  $areas  Each area's title, by the area.
     * @param  LoggerInterface  $log  Where what is left out is logged.
     * @return list<array{name: string, title: string, area: string, group: string, cells: array{view: GridBox, create: GridBox, edit: GridBox, delete: GridBox}, ticks: list<GridBox>}>
     */
    private static function rows(array $rows, array $entries, array $known, array $areas, LoggerInterface $log): array
    {
        $built = [];
        $drawn = [];
        foreach ($rows as $row) {
            $name = is_array($row) ? self::text($row, 'name') : null;
            $title = is_array($row) ? self::text($row, 'title') : null;
            $area = is_array($row) ? self::text($row, 'area') : null;
            $group = is_array($row) ? self::text($row, 'group') : null;
            if (! is_array($row) || $name === null || $title === null || $group === null || $area === null || ! isset($areas[$area])) {
                $log->warning('A row of the catalogue is left out of the permissions screens: it lacks its name, its title or its group, or its area is not known', ['row' => $name ?? '']);

                continue;
            }
            $sentences = is_array($row['cells'] ?? null) ? $row['cells'] : [];
            $cell = static function (string $column) use ($entries, $known, $name, $sentences, &$drawn): GridBox {
                $under = [];
                foreach ($entries as $key => $entry) {
                    if (($entry['row'] ?? null) === $name && ($entry['column'] ?? null) === $column && ! isset($entry['tick']) && ($entry['builtIn'] ?? false) !== true) {
                        $under[] = $known[$key];
                        $drawn[$key] = true;
                    }
                }
                $sentence = $sentences[$column] ?? null;

                return new GridBox($column, self::COLUMNS[$column], false, is_string($sentence) && $sentence !== '' ? $sentence : null, $under);
            };
            $cells = ['view' => $cell('view'), 'create' => $cell('create'), 'edit' => $cell('edit'), 'delete' => $cell('delete')];
            $ticks = [];
            foreach (is_array($row['ticks'] ?? null) ? $row['ticks'] : [] as $tick) {
                $box = is_array($tick) ? self::tick($tick, $name, $entries, $known, $log) : null;
                if ($box === null) {
                    $log->warning('A tick of the catalogue is left out of the permissions screens: it lacks its name or its label, or no permission is on it', ['row' => $name]);

                    continue;
                }
                $ticks[] = $box;
                foreach ($box->permissions as $permission) {
                    $drawn[$permission->key] = true;
                }
            }
            $built[] = ['name' => $name, 'title' => $title, 'area' => $area, 'group' => $group, 'cells' => $cells, 'ticks' => $ticks];
        }
        foreach ($entries as $key => $entry) {
            if (isset($entry['row']) && ! isset($drawn[$key])) {
                $log->warning('A permission is left out of the permissions screens: the row or the tick it is placed on is not drawn', ['permission' => $key]);
            }
        }

        return $built;
    }

    /**
     * One extra tick of a row, with the permissions the catalogue of permissions places on it; null where
     * it lacks its name or its label, or none of its permissions is so placed. A permission it names that
     * is not so placed is left out and logged.
     *
     * @param  array<array-key, mixed>  $tick  The tick's entry in the catalogue of rows.
     * @param  string  $row  The row's name.
     * @param  array<string, array<array-key, mixed>>  $entries  Each known permission's entry, by key.
     * @param  array<string, SinglePermission>  $known  Each known permission, by key.
     * @param  LoggerInterface  $log  Where what is left out is logged.
     */
    private static function tick(array $tick, string $row, array $entries, array $known, LoggerInterface $log): ?GridBox
    {
        $name = self::text($tick, 'name');
        $label = self::text($tick, 'label');
        if ($name === null || $label === null) {
            return null;
        }
        $under = [];
        foreach (is_array($tick['permissions'] ?? null) ? $tick['permissions'] : [] as $key) {
            $entry = is_string($key) ? ($entries[$key] ?? null) : null;
            if (! is_string($key) || $entry === null || ($entry['row'] ?? null) !== $row || ($entry['tick'] ?? null) !== $name) {
                $log->warning('A permission of a tick is left out of the permissions screens: the catalogue of permissions does not know it, or places it elsewhere', ['row' => $row, 'tick' => $name, 'permission' => is_string($key) ? $key : '']);

                continue;
            }
            $under[] = $known[$key];
        }

        return $under === [] ? null : new GridBox($name, $label, true, self::text($tick, 'sentence'), $under, self::text($tick, 'heading'));
    }

    /**
     * The block of built-in permissions of each group that has any: a line for each holder, holders of
     * exactly the same things named together, in the order of the catalogue of relationships, pairs after.
     * A holder with no title, and a group the tags do not name, are left out and logged.
     *
     * @param  array<string, array<array-key, mixed>>  $entries  Each known permission's entry, by key.
     * @param  array<string, SinglePermission>  $known  Each known permission, by key.
     * @param  array<array-key, mixed>  $relationships  The catalogue of relationships.
     * @param  array<string, array{area: string, title: string}>  $titles  Each tag's area and title.
     * @param  LoggerInterface  $log  Where what is left out is logged.
     * @return array<string, BuiltInBlock> By group.
     */
    private static function blocks(array $entries, array $known, array $relationships, array $titles, LoggerInterface $log): array
    {
        $order = array_flip(array_map(strval(...), array_keys($relationships)));
        $byGroup = [];
        foreach ($entries as $key => $entry) {
            if (($entry['builtIn'] ?? false) !== true) {
                continue;
            }
            $group = self::text($entry, 'group');
            if ($group === null || ! isset($titles[$group])) {
                $log->warning('A built-in permission is left out of the permissions screens: its group is not a tag the contract names', ['permission' => $key]);

                continue;
            }
            foreach (is_array($entry['builtInFor'] ?? null) ? $entry['builtInFor'] : [] as $holder) {
                $who = is_string($holder) || is_array($holder) ? self::holder($holder, $relationships) : null;
                $name = is_array($holder) && is_string($holder['name'] ?? null) ? $holder['name'] : $holder;
                if ($who === null) {
                    $log->warning('A holder of a built-in permission is left out of the permissions screens: the catalogue gives it no title', ['permission' => $key]);

                    continue;
                }
                $byGroup[$group][$who['id']]['title'] = $who['title'];
                $byGroup[$group][$who['id']]['rank'] = is_string($name) ? ($order[$name] ?? count($order)) : count($order) + 1;
                $byGroup[$group][$who['id']]['words'][] = $known[$key]->words;
            }
        }
        $blocks = [];
        foreach ($byGroup as $group => $holders) {
            uasort($holders, static fn (array $one, array $other): int => $one['rank'] <=> $other['rank']);
            $lines = [];
            foreach ($holders as $holder) {
                $same = implode("\n", $holder['words']);
                $lines[$same] ??= ['holders' => [], 'words' => $holder['words']];
                $lines[$same]['holders'][] = $holder['title'];
            }
            $blocks[$group] = new BuiltInBlock($group, $titles[$group]['title'], array_values(array_map(static fn (array $line): BuiltInLine => new BuiltInLine($line['holders'], $line['words']), $lines)));
        }

        return $blocks;
    }

    /**
     * One holder of a built-in permission, by an id that is the same for the same holder, and its title: a
     * relationship's or a built-in holder's from the holders given, a pair's (`forEach`) its own; null where it has none.
     *
     * @param  string|array<array-key, mixed>  $holder  A holder's name, alone or as `{name}`, or a pair that must hold at once, as `builtInFor` lists it.
     * @param  array<array-key, mixed>  $relationships  The catalogue of relationships.
     * @return ?array{id: string, title: string}
     */
    private static function holder(string|array $holder, array $relationships): ?array
    {
        if (is_array($holder) && is_string($holder['name'] ?? null)) {
            $holder = $holder['name'];
        }
        if (is_string($holder)) {
            $entry = $relationships[$holder] ?? null;
            $title = is_array($entry) ? self::text($entry, 'title') : null;

            return $title === null ? null : ['id' => $holder, 'title' => $title];
        }
        if (! is_array($holder['forEach'] ?? null)) {
            return null;
        }
        $title = self::text($holder, 'title');

        return $title === null ? null : ['id' => 'forEach:'.(string) json_encode($holder['forEach']), 'title' => $title];
    }

    /**
     * A field of an entry that is text, not empty; null otherwise.
     *
     * @param  array<array-key, mixed>  $entry  The entry.
     * @param  string  $field  The field.
     */
    private static function text(array $entry, string $field): ?string
    {
        $value = $entry[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
