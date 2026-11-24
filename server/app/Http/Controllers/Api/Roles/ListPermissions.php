<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\Permission as PermissionKey;
use App\Enums\Catalogue\Relationship;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Roles\BuiltInPermissionHolder;
use App\Http\Resources\Roles\Permission;
use App\Http\Resources\Roles\PermissionList;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\PermissionCatalogue;
use App\Support\JobQueue\SectionPager;
use App\Support\Refusal;
use Illuminate\Routing\Router;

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
     * @param  PermissionCatalogue  $catalogue  Works out the catalogue from what the operations declare.
     * @param  ContractGenerator  $generator  Reads what each operation declares.
     * @param  Router  $router  The routes.
     */
    public function __construct(
        private SectionPager $pager,
        private PermissionCatalogue $catalogue,
        private ContractGenerator $generator,
        private Router $router,
    ) {}

    /**
     * One page of the catalogue.
     *
     * @param  PagedListRequest  $request  The page.
     * @return PermissionList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): PermissionList|Refusal
    {
        $entries = $this->catalogue->catalogues($this->generator->operationsOf($this->router->getRoutes()->getRoutes()))['permissions'];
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

        return new PermissionList($items, $page->nextCursor);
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
            $key->readsPersonalData() ? true : null,
            ($entry['heldInGoodStanding'] ?? false) === true ? true : null,
            $key->mayBeLimitedTo() === [] ? null : $key->mayBeLimitedTo(),
            $builtIn && $under18 !== [] ? $under18 : null,
        );
    }
}
