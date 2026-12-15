<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\Sessions\AreaRepository;
use App\Http\Resources\Reference;
use App\Models\Areas\Area;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Areas\AreaChain;
use App\Support\Refusal;
use App\Support\Sessions\AreaDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The areas sessions are held in, as the events part reads them (docs/design.md EVT-25, ACC-29, D305): any
 * area, retired or not, found by its public id or its row, with the address in force there, which is its
 * own or the nearest one above that has one, read as the area's own read works it out. Areas are made,
 * changed and retired by the areas part alone; nothing here writes one.
 */
final readonly class SessionAreas implements AreaRepository
{
    /**
     * @param  CursorPager  $pager  Pages the list of the areas offered.
     */
    public function __construct(
        private CursorPager $pager,
    ) {}

    /**
     * An area by its public id, retired or not, with no address read.
     *
     * @param  string  $areaId  The public id as it arrived.
     */
    #[\Override]
    public function find(string $areaId): ?AreaDetails
    {
        if (preg_match('/^[0-9A-Za-z]{22}$/', $areaId) !== 1) {
            return null;
        }
        $area = Area::query()->where('public_id', $areaId)->first();

        return $area === null ? null : new AreaDetails($area->id, $area->public_id, $area->name, $area->retired_at !== null, null);
    }

    /**
     * The areas of some row keys, retired ones included, each with its address, read in two statements
     * however deep they sit.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, AreaDetails> By row key, lowest first; a key that names no area is left out.
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        /** @var list<Area> $areas */
        $areas = array_values(Area::query()->whereIn('id', array_values(array_unique($keys)))->orderBy('id')->get()->all());
        $above = Area::above($areas);
        $found = [];
        foreach ($areas as $area) {
            $holder = AreaChain::of($area, $above)->addressHolder();
            $found[$area->id] = new AreaDetails($area->id, $area->public_id, $area->name, $area->retired_at !== null, $holder?->ownAddress());
        }

        return $found;
    }

    /**
     * The areas of some public ids, retired ones included, in one statement, with no address: an id not of
     * the shape of one is left out unread.
     *
     * @param  list<string>  $ids  The public ids.
     * @return array<string, AreaDetails> By public id; an id that names no area is left out.
     */
    #[\Override]
    public function getByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => preg_match('/^[0-9A-Za-z]{22}$/', $id) === 1)));
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach (Area::query()->whereIn('public_id', $ids)->orderBy('id')->get()->all() as $area) {
            $found[$area->public_id] = new AreaDetails($area->id, $area->public_id, $area->name, $area->retired_at !== null, null);
        }

        return $found;
    }

    /**
     * Take an area's row for update until the caller's transaction ends.
     *
     * @param  int  $key  The area's row key.
     */
    #[\Override]
    public function lockForUpdate(int $key): bool
    {
        return Area::query()->whereKey($key)->lockForUpdate()->first(['id']) !== null;
    }

    /**
     * One page of the areas not retired, by name then id, read in one statement.
     *
     * @param  PageRequest  $page  The page asked for.
     */
    #[\Override]
    public function listOffered(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = Area::query()->select(['id', 'public_id', 'name'])->whereNull('retired_at')->orderBy('name')->orderBy('id');
        $areas = $this->pager->page($ordered, $page);
        if ($areas instanceof Refusal) {
            return $areas;
        }

        /** @var list<Area> $items */
        $items = $areas->items;

        return $areas->withItems(array_map(static fn (Area $area): Reference => Reference::of($area), $items));
    }

    /**
     * Every area not retired, by name then id, read in one statement.
     *
     * @return list<Reference>
     */
    #[\Override]
    public function listAllOffered(): array
    {
        return array_values(array_map(
            static fn (Area $area): Reference => Reference::of($area),
            Area::query()->select(['id', 'public_id', 'name'])->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all(),
        ));
    }
}
