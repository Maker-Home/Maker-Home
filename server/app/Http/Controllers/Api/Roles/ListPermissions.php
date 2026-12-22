<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission as PermissionKey;
use App\Enums\Catalogue\Relationship;
use App\Http\Requests\Roles\ListPermissionsRequest;
use App\Http\Resources\Roles\BuiltInPermissionHolder;
use App\Http\Resources\Roles\Permission;
use App\Http\Resources\Roles\PermissionList;
use App\Services\Contract\PermissionEntries;
use App\Support\Api\SectionPager;
use App\Support\Refusal;

/**
 * List the catalogue of permissions (docs/design.md PRM-1, PRM-8): every row of `x-catalogues.permissions`,
 * in the catalogue's order, for the screen that sets what a role may do.
 *
 * The list names no record, so a relationship reaches none of it: only a caller who holds
 * `system.role.view` for everyone reaches it.
 */
final readonly class ListPermissions
{
    /**
     * @param  SectionPager  $pager  Pages the list.
     * @param  PermissionEntries  $entries  The catalogue's entries, worked out once for the process.
     */
    public function __construct(
        private SectionPager $pager,
        private PermissionEntries $entries,
    ) {}

    /**
     * One page of the catalogue.
     *
     * @param  ListPermissionsRequest  $request  The page, as large as the catalogue.
     * @return PermissionList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListPermissionsRequest $request): PermissionList|Refusal
    {
        $entries = $this->entries->all();
        $rows = [];
        foreach (PermissionKey::cases() as $key) {
            $entry = $entries[$key->value] ?? null;
            if ($entry !== null) {
                $rows[] = self::rowOf($key, $entry);
            }
        }
        $page = $this->pager->page([$rows], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        /** @var list<Permission> $items */
        $items = $page->items;

        return new PermissionList($items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }

    /**
     * One row, from the catalogue's entry for the key.
     *
     * @param  PermissionKey  $key  The key.
     * @param  array<string, mixed>  $entry  Its entry in `x-catalogues.permissions`.
     */
    private static function rowOf(PermissionKey $key, array $entry): Permission
    {
        $text = static fn (string $field): ?string => isset($entry[$field]) && is_string($entry[$field]) ? $entry[$field] : null;
        $builtIn = ($entry['builtIn'] ?? false) === true;
        $holders = [];
        foreach ($builtIn && is_array($entry['builtInFor'] ?? null) ? $entry['builtInFor'] : [] as $holder) {
            $holders[] = is_string($holder) ? new BuiltInPermissionHolder($holder, null, null)
                : new BuiltInPermissionHolder(null, is_array($holder['forEach'] ?? null) ? array_map('strval', $holder['forEach']) : [], is_string($holder['title'] ?? null) ? $holder['title'] : '');
        }
        $under18 = array_values(array_filter(array_map(static fn (mixed $name): ?Relationship => is_string($name) ? Relationship::tryFrom($name) : null, is_array($entry['relationshipsUnder18'] ?? null) ? $entry['relationshipsUnder18'] : [])));

        return new Permission(
            $key,
            $key->area(),
            (string) $text('group'),
            $text('resource'),
            $text('action'),
            $text('verb'),
            (string) $text('words'),
            $text('sentence'),
            (string) $text('meaning'),
            $text('row'),
            $text('column'),
            $text('tick'),
            $builtIn ? true : null,
            $builtIn ? $holders : null,
            ($entry['grantedInGoodStanding'] ?? false) === true ? true : null,
            $key->mayBeLimitedTo() === [] ? null : $key->mayBeLimitedTo(),
            $builtIn && $under18 !== [] ? $under18 : null,
        );
    }
}
