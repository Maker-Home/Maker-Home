<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Shops\Shop;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaChange;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The areas (docs/design.md ACC-29, ACC-12, R598): the one place an area is made, changed, retired,
 * marked out of service and returned to it, found and listed. Who may do so is the permission
 * function's; each change is audited.
 *
 * An area is a name an admin types, with the shop it belongs to or none, and whether it is an outside
 * door of the building. The shop a change names is the caller's to find and lock first, so it is not
 * retired while the area is given it. An area is retired and never deleted, and is not retired while hardware
 * that is not retired is located at it. A retired area is still read and listed, and takes no change.
 * Each change takes the area's row for update, so two changes of one area take turns, and writes nothing
 * where nothing changes.
 */
final readonly class Areas
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The moment of a mark or a retirement.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private ClockInterface $clock,
    ) {}

    /**
     * Make an area, in service. The caller has its actor set.
     *
     * @param  string  $name  Its name, 1 to 100 characters.
     * @param  ?Shop  $shop  The shop it belongs to, not retired and locked; null for none.
     * @param  bool  $outsideDoor  Whether it is an outside door of the building.
     */
    public function create(string $name, ?Shop $shop, bool $outsideDoor): Area
    {
        return $this->database->transaction(static function () use ($name, $shop, $outsideDoor): Area {
            $area = new Area([
                'name' => $name,
                'shop_id' => $shop?->id,
                'outside_door' => $outsideDoor,
                'out_of_service_reason' => null,
                'out_of_service_since' => null,
                'out_of_service_by_person_id' => null,
                'retired_at' => null,
            ]);
            $area->save();

            return $area;
        });
    }

    /**
     * Change an area's name, its shop or whether it is an outside door. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @param  AreaChange  $change  What changes.
     * @return Area|Refusal The area as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function change(Area $area, AreaChange $change): Area|Refusal
    {
        return $this->act($area, static function (Area $locked) use ($change): Area {
            if ($change->name !== null) {
                $locked->name = $change->name;
            }
            if ($change->changesShop) {
                $locked->shop_id = $change->shop?->id;
            }
            if ($change->outsideDoor !== null) {
                $locked->outside_door = $change->outsideDoor;
            }

            return $locked;
        });
    }

    /**
     * Mark an area out of service, or give its mark a new reason. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @param  string  $reason  The reason, one line of 1 to 200 characters.
     * @param  ?Person  $by  Who marks it; null where nobody on record does.
     * @return Area|Refusal The area as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function takeOutOfService(Area $area, string $reason, ?Person $by): Area|Refusal
    {
        $now = $this->now();

        return $this->act($area, static function (Area $locked) use ($reason, $by, $now): Area {
            $locked->markOutOfService($reason, $now, $by?->id);

            return $locked;
        });
    }

    /**
     * Return an area to service. One in service is left as it is. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @return Area|Refusal The area as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function returnToService(Area $area): Area|Refusal
    {
        return $this->act($area, static function (Area $locked): Area {
            $locked->returnToService();

            return $locked;
        });
    }

    /**
     * Retire an area now. One retired already is left as it is. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @return Area|Refusal The area as it now stands, or a refusal with code `stillInUse` while hardware
     *                      that is not retired is located at it.
     */
    public function retire(Area $area): Area|Refusal
    {
        return $this->database->transaction(function () use ($area): Area|Refusal {
            $stored = $this->locked($area->id) ?? throw new \LogicException('An area is never deleted.');
            if ($stored->retired_at !== null) {
                return $stored;
            }
            if (Hardware::query()->where('area_id', $stored->id)->whereNull('retired_at')->exists()) {
                return new Refusal(
                    RefusalCode::StillInUse,
                    'Hardware is still located at this area. Move it or retire it first.',
                    'Hardware that is not retired is located at the area.',
                );
            }
            $stored->retired_at = $this->now();
            $stored->save();

            return $stored;
        });
    }

    /**
     * An area by its public id, retired or not.
     *
     * @param  string  $publicId  The public id as it arrived.
     */
    public function record(string $publicId): ?Area
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? Area::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * An area that is not retired, by its public id, taken for update until the caller's transaction
     * ends, so it is not retired while hardware is located at it.
     *
     * @param  string  $publicId  The public id as it arrived.
     * @return ?Area Null for an id that names no area, or one retired.
     */
    public function inUseForUpdate(string $publicId): ?Area
    {
        $area = $this->record($publicId);
        $locked = $area === null ? null : $this->locked($area->id);

        return $locked !== null && $locked->retired_at === null ? $locked : null;
    }

    /**
     * One page of the areas, retired ones included, by name.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?list<int>  $shopKeys  Only areas of these shops, by row key; null for every area.
     * @param  ?Shop  $shop  Only areas of this shop; null for any.
     * @param  ?bool  $outsideDoor  Only areas that are outside doors, or only those that are not; null for both.
     * @param  ?bool  $inService  Only areas in service, or only those out of it; null for both.
     * @return Page<Area>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?array $shopKeys, ?Shop $shop, ?bool $outsideDoor, ?bool $inService): Page|Refusal
    {
        $query = Area::query();
        if ($shopKeys !== null) {
            $query->whereIn('shop_id', $shopKeys);
        }
        if ($shop !== null) {
            $query->where('shop_id', $shop->id);
        }
        if ($outsideDoor !== null) {
            $query->where('outside_door', $outsideDoor);
        }
        if ($inService !== null) {
            $inService ? $query->whereNull('out_of_service_since') : $query->whereNotNull('out_of_service_since');
        }
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query->orderBy('name')->orderBy('id');

        /** @var Page<Area>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * Move every mark a person merged into another made to the person kept, through the audit path.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    public function moveReferences(Person $from, Person $to): void
    {
        foreach (Area::query()->where('out_of_service_by_person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $area) {
            $area->out_of_service_by_person_id = $to->id;
            $area->save();
        }
    }

    /**
     * Change an area that is not retired, under a lock, saving it where the change changed anything.
     *
     * @param  Area  $area  The area, read before the transaction.
     * @param  \Closure(Area): Area  $change  The change, on the locked copy.
     */
    private function act(Area $area, \Closure $change): Area|Refusal
    {
        return $this->database->transaction(function () use ($area, $change): Area|Refusal {
            $locked = $this->locked($area->id);
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $changed = $change($locked);
            if ($changed->isDirty()) {
                $changed->save();
            }

            return $changed;
        });
    }

    /**
     * An area read again inside the transaction, locked until it ends; null when it is gone.
     *
     * @param  int  $key  Its row key.
     */
    private function locked(int $key): ?Area
    {
        return Area::query()->whereKey($key)->lockForUpdate()->first();
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
