<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaChange;
use App\Support\Areas\AreaTreeSql;
use App\Support\People\PostalAddress;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The areas (docs/design.md ACC-29, ACC-12, R598, D284, D285): the one place an area is made, changed,
 * moved inside another, retired, marked out of service and returned to it, found and listed. Who may do
 * so is the permission function's; each change is audited.
 *
 * An area is a name an admin types, with the area it sits inside or none, and an address of its own or
 * none. Areas nest {@see Area::MOST_LEVELS} levels deep at most, and never in a loop: a parent is refused
 * where it is the area itself or inside it, or where the area, or anything inside it, would sit deeper.
 * Every write that sets a parent takes one named lock on the tree first, before any row, so two moves at
 * once take turns and make no loop. The parent a write names is the caller's to find and lock, so it is
 * not retired while the area goes inside it.
 *
 * An area is retired and never deleted, and is not retired while an area or a tool that is not retired
 * is inside it, or hardware that is not retired is located at it. A retired area is
 * still read and listed, and takes no change. Each change takes the area's row for update, so two changes
 * of one area take turns, and writes nothing where nothing changes.
 */
final readonly class Areas
{
    /** The name of the lock on the tree. */
    private const string TREE_LOCK = 'areas.tree';

    /** How long a write waits for another write of the tree. */
    private const float TREE_LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The moment of a mark or a retirement.
     * @param  NamedLock  $locks  The lock on the tree.
     * @param  KeyColumns  $keyColumns  Writes who marks it out of service, the integration key's column once it is there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private NamedLock $locks,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Take the lock on the tree until the caller's transaction ends. A write that sets a parent takes it
     * before it finds and locks the parent, so two moves at once never wait on each other's rows.
     *
     * @throws \RuntimeException When another write of the tree holds it too long.
     * @throws \LogicException When no transaction is open.
     */
    public function lockTree(): void
    {
        if (! $this->locks->takeForTransaction(self::TREE_LOCK, self::TREE_LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another change of the areas took too long.');
        }
    }

    /**
     * Make an area, in service. The caller has its actor set.
     *
     * @param  string  $name  Its name, 1 to 100 characters.
     * @param  ?Area  $parent  The area it goes inside, not retired and locked; null for the top.
     * @param  ?PostalAddress  $address  Its own address; null for none, when it takes the address above.
     * @return Area|Refusal A refusal with code `parentNotAllowed` where the parent is on the last level.
     */
    public function create(string $name, ?Area $parent, ?PostalAddress $address): Area|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($name, $parent, $address): Area|Refusal {
            if ($parent !== null) {
                $this->lockTree();
                if (count($parent->chain()->areas) + 1 > Area::MOST_LEVELS) {
                    return self::parentNotAllowed();
                }
            }
            $area = new Area([
                'name' => $name,
                'parent_id' => $parent?->id,
                'out_of_service_reason' => null,
                'out_of_service_since' => null,
                'out_of_service_by_person_id' => null,
                'retired_at' => null,
            ]);
            $area->setOwnAddress($address);
            $area->save();

            return $area;
        });
    }

    /**
     * Change an area's name, the area it is inside or its own address. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @param  AreaChange  $change  What changes.
     * @return Area|Refusal The area as it now stands, or a refusal with code `notFound` for one retired,
     *                      or `parentNotAllowed` for a parent that is the area itself, is inside it, or
     *                      would put it or an area inside it on a fifth level.
     */
    public function change(Area $area, AreaChange $change): Area|Refusal
    {
        if ($change->changesParent) {
            return $this->connections->connection()->transaction(function () use ($area, $change): Area|Refusal {
                $this->lockTree();

                return $this->act($area, fn (Area $locked): Area|Refusal => $this->moved($locked, $change));
            });
        }

        return $this->act($area, static fn (Area $locked): Area => self::changed($locked, $change));
    }

    /**
     * Mark an area out of service, or give its mark a new reason. Everything inside it is then out of
     * service too, worked out when asked. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @param  string  $reason  The reason, one line of 1 to 200 characters.
     * @param  ActedBy  $by  Who marks it: a person, an integration key, or the system.
     * @return Area|Refusal The area as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function takeOutOfService(Area $area, string $reason, ActedBy $by): Area|Refusal
    {
        $now = $this->now();
        $columns = $this->keyColumns->columns($by, 'areas', 'out_of_service');

        return $this->act($area, static function (Area $locked) use ($reason, $columns, $now): Area {
            $locked->markOutOfService($reason, $now, $columns);

            return $locked;
        });
    }

    /**
     * Lift an area's own mark. One without a mark is left as it is, and a mark above it stays. The
     * caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @return Area|Refusal The area as it now stands, or a refusal with code `notFound` for one retired.
     */
    public function returnToService(Area $area): Area|Refusal
    {
        $nobody = $this->keyColumns->columns(ActedBy::system(), 'areas', 'out_of_service');

        return $this->act($area, static function (Area $locked) use ($nobody): Area {
            $locked->returnToService($nobody);

            return $locked;
        });
    }

    /**
     * Retire an area now. One retired already is left as it is. The caller has its actor set.
     *
     * @param  Area  $area  The area the path named.
     * @return Area|Refusal The area as it now stands, or a refusal with code `stillInUse` while an area or
     *                      a tool that is not retired is inside it, or hardware that is not retired is
     *                      located at it.
     */
    public function retire(Area $area): Area|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($area): Area|Refusal {
            $stored = $this->locked($area->id) ?? throw new \LogicException('An area is never deleted.');
            if ($stored->retired_at !== null) {
                return $stored;
            }
            $inUse = Area::query()->where('parent_id', $stored->id)->whereNull('retired_at')->exists()
                || Tool::query()->where('area_id', $stored->id)->whereNull('retired_at')->exists()
                || Hardware::query()->where('area_id', $stored->id)->whereNull('retired_at')->exists();
            if ($inUse) {
                return new Refusal(
                    RefusalCode::StillInUse,
                    'Something is still in this area. Move or delete the areas, tools and hardware in it first.',
                    'An area or a tool inside the area, or hardware located at it, is not retired.',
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
     * The first area by a name, retired or not; null for none. For the samples, which make their areas
     * once.
     *
     * @param  string  $name  The name.
     */
    public function named(string $name): ?Area
    {
        return Area::query()->where('name', $name)->orderBy('id')->first();
    }

    /**
     * An area that is not retired, by its public id, taken for update until the caller's transaction
     * ends, so it is not retired while something goes inside it or is located at it.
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
     * The row keys of some areas and of every area inside them, read in one statement; an id that names
     * no area is left out.
     *
     * @param  list<string>  $publicIds  The public ids.
     * @return list<int>
     */
    public function keysWithin(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        /** @var list<object{id: int|string}> $rows */
        $rows = $this->connections->connection()->select(AreaTreeSql::insideByPublicIds(count($publicIds)), $publicIds);

        return array_map(static fn (object $row): int => (int) $row->id, $rows);
    }

    /**
     * One page of the areas, retired ones included, by name.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?list<int>  $within  Only these areas, by row key; null for every area.
     * @param  ?Area  $parent  Only the areas directly inside this one; null for any.
     * @param  ?bool  $inService  Only areas in service, or only those out of it, each read up the tree; null for both.
     * @return Page<Area>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?array $within, ?Area $parent, ?bool $inService): Page|Refusal
    {
        $query = Area::query();
        if ($within !== null) {
            $within === [] ? $query->whereRaw('false') : $query->whereIn('id', $within);
        }
        if ($parent !== null) {
            $query->where('parent_id', $parent->id);
        }
        if ($inService !== null) {
            $query->whereRaw(($inService ? 'NOT ' : '').AreaTreeSql::markedFrom('areas.id'));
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
     * The refusal of a parent the tree does not allow.
     */
    private static function parentNotAllowed(): Refusal
    {
        return new Refusal(
            RefusalCode::ParentNotAllowed,
            'This area cannot go inside that one. Choose an area that is not inside it, with fewer levels above it.',
            'The parent is the area itself or inside it, or the area or one inside it would be deeper than four levels.',
            ['parentId' => 'Choose another area.'],
        );
    }

    /**
     * The name and the address of a change, on the locked copy.
     *
     * @param  Area  $locked  The area, locked.
     * @param  AreaChange  $change  What changes.
     */
    private static function changed(Area $locked, AreaChange $change): Area
    {
        if ($change->name !== null) {
            $locked->name = $change->name;
        }
        if ($change->changesAddress) {
            $locked->setOwnAddress($change->address);
        }

        return $locked;
    }

    /**
     * A change that sets the parent, under the lock on the tree: refused where the tree does not allow
     * it, and otherwise made with the rest of the change.
     *
     * @param  Area  $locked  The area, locked.
     * @param  AreaChange  $change  What changes.
     */
    private function moved(Area $locked, AreaChange $change): Area|Refusal
    {
        $parent = $change->parent;
        if ($parent !== null) {
            $chain = $parent->chain();
            if (in_array($locked->id, array_map(static fn (Area $area): int => $area->id, $chain->areas), true)) {
                return self::parentNotAllowed();
            }
            /** @var list<object{levels: int|string|null}> $rows */
            $rows = $this->connections->connection()->select(AreaTreeSql::levelsBelow(), [$locked->id]);
            $below = (int) ($rows[0]->levels ?? 1);
            if (count($chain->areas) + $below > Area::MOST_LEVELS) {
                return self::parentNotAllowed();
            }
        }
        $locked->parent_id = $parent?->id;

        return self::changed($locked, $change);
    }

    /**
     * Change an area that is not retired, under a lock, saving it where the change changed anything.
     *
     * @param  Area  $area  The area, read before the transaction.
     * @param  \Closure(Area): (Area|Refusal)  $change  The change, on the locked copy.
     */
    private function act(Area $area, \Closure $change): Area|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($area, $change): Area|Refusal {
            $locked = $this->locked($area->id);
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $changed = $change($locked);
            if ($changed instanceof Area && $changed->isDirty()) {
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
