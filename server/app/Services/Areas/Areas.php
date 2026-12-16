<?php

declare(strict_types=1);

namespace App\Services\Areas;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Services\Access\PlaceAgeLines;
use App\Services\Hardware\HardwareChanges;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Tools\Tools;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Areas\AreaChange;
use App\Support\Areas\AreaRetirement;
use App\Support\Areas\AreaTreeSql;
use App\Support\Areas\RetireRefused;
use App\Support\People\PostalAddress;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tools\ToolChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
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
 * An area is retired and never deleted. One that anything still uses ({@see RetireContents}) is retired
 * only with the area that takes what uses it: each thing moves there through the code that moves it by
 * hand, so it is audited as such a move is, and the area is retired in the same transaction, or nothing
 * is. Its age lines alone never ask for one. A retired area is still read and listed, and takes no
 * change. Each change takes the area's row for update, so two changes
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
     * @param  ClockInterface  $clock  The moment of a mark or a retirement.
     * @param  NamedLock  $locks  The lock on the tree.
     * @param  KeyColumns  $keyColumns  Writes who marks it out of service, the integration key's column once it is there.
     * @param  Tools  $tools  Moves the tools of an area retired.
     * @param  HardwareService  $hardware  Moves the hardware located at an area retired, never touching its key.
     * @param  PlaceAgeLines  $ageLines  Gives a new area each band's default line.
     * @param  RetireContents  $contents  What retiring an area moves.
     * @param  HardwareChanges  $hardwareChanges  Tells the hardware located at an area, or beneath it, of its new name or mark (HW-7).
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private NamedLock $locks,
        private KeyColumns $keyColumns,
        private Tools $tools,
        private HardwareService $hardware,
        private PlaceAgeLines $ageLines,
        private RetireContents $contents,
        private HardwareChanges $hardwareChanges,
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
        if (! $this->locks->acquireForTransaction(self::TREE_LOCK, self::TREE_LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another change of the areas took too long.');
        }
    }

    /**
     * Make an area, in service, with each band's default line (AGE-3). The caller has its actor set.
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
            $this->ageLines->startArea($area);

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

        return $this->act($area, function (Area $locked) use ($change): Area {
            $changed = self::changed($locked, $change);
            if ($changed->isDirty('name')) {
                $this->hardwareChanges->announceAt($changed, false, ['location', 'area']);
            }

            return $changed;
        });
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

        return $this->act($area, function (Area $locked) use ($reason, $columns, $now): Area {
            $locked->markOutOfService($reason, $now, $columns);
            $this->markChanged($locked);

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

        return $this->act($area, function (Area $locked) use ($nobody): Area {
            $locked->returnToService($nobody);
            $this->markChanged($locked);

            return $locked;
        });
    }

    /**
     * Tell the hardware located at an area, or beneath it, that a mark changed, where it did (HW-7).
     *
     * @param  Area  $locked  The area, changed and not saved yet.
     */
    private function markChanged(Area $locked): void
    {
        if ($locked->isDirty(['out_of_service_since', 'out_of_service_reason'])) {
            $this->hardwareChanges->announceAt($locked, true, ['inService', 'outOfServiceReason', 'unlockedUntil', 'cannotUnlockReason']);
        }
    }

    /**
     * Retire an area now, moving what uses it to the area that takes it. One retired already is left as it
     * is, and nothing moves. Under the lock on the tree, every area directly inside it goes inside the area
     * that takes them, every tool of it becomes a tool of that area, and every piece of hardware located at
     * it is located there, its key untouched; every coming session held in it is held there, its times
     * kept, as a change of its areas by hand moves it; every coming session and every program whose access
     * opens it opens that area in its place, once, the retired area's door kept unlocked turned off; every
     * certification that belongs to it belongs to that area; and that area is given, band by band, the
     * retired area's age line where it is stricter. Retired, canceled and past records stay where they are.
     * Where any move is refused, nothing moves and the area is not retired. The caller has its actor set.
     *
     * Locks are taken in this order: the area retired, which the version check of the call locks first; the
     * tree and the area that takes it, the caller's; then each record as {@see RetireContents} lists it,
     * the areas, the tools, the hardware, the sessions lower key first, the programs lower key first, the lock
     * of roles and certifications with the certifications lower key first; and last the rows of the age
     * lines of the area that takes it. A move of a session takes its row, which is held, and then the area
     * that takes it, which is held too, so a save that puts a session in the area retired, which takes the
     * session and then the area, waits for the retiring and then finds the area retired. A save of a session
     * already held in the area retired, whose call took the session's row by its version check before the
     * area, meets the retiring the other way round: the database ends one of the two for a deadlock, and
     * the call's transaction step runs it again whole (API-28), when it waits for the other. Access saved
     * meanwhile takes each area it names for update before reading whether it is retired, so it waits too.
     *
     * @param  Area  $area  The area the path named.
     * @param  ?Area  $moveTo  The area that takes what uses it, not retired and locked, which the caller
     *                         may manage; null where none was named.
     * @param  ?\Closure(AreaRetirement): ?Refusal  $mayMove  Asked, with what is about to move, whether the
     *                                                        caller may move it; a refusal moves nothing and
     *                                                        retires nothing. Null asks nothing.
     * @param  ?\Closure(Area, Area, AreaRetirement): ?Refusal  $moveUses  Moves the sessions, the access, the
     *                                                                     certifications and the age lines that use it,
     *                                                                     given the area retired, the area that takes it
     *                                                                     and what moves ({@see RetireUseMoves}); a
     *                                                                     refusal moves nothing and retires nothing.
     *                                                                     Null where none of them is to move.
     * @return Area|Refusal The area as it now stands, or a refusal with code `stillInUse` where anything
     *                      uses it and no area takes it, `unknownReference` for an area to take it that is
     *                      the area itself or inside it, `parentNotAllowed` where an area inside would then
     *                      be deeper than the tree allows, `locationFull` where the area that takes the
     *                      hardware would hold more than it may, `areaClash` for a session moved to a time
     *                      the area that takes it is held, unless a double booking is allowed, what a move
     *                      by hand refuses of any record, or what $mayMove refused.
     */
    public function retire(Area $area, ?Area $moveTo = null, ?\Closure $mayMove = null, ?\Closure $moveUses = null): Area|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($area, $moveTo, $mayMove, $moveUses): Area|Refusal {
                if ($moveTo !== null) {
                    $this->lockTree();
                }
                $stored = $this->locked($area->id) ?? throw new \LogicException('An area is never deleted.');
                if ($stored->retired_at !== null) {
                    return $stored;
                }
                // Each is locked as it is listed, so only what still uses it when the lock is held moves, and
                // a record moved away meanwhile is left where it went.
                $contents = $this->contents->forRetiring($stored, $moveTo);
                if ($moveTo === null) {
                    if ($contents->needsMoveTo()) {
                        return self::stillInUse($contents);
                    }
                } else {
                    if ($moveTo->id === $stored->id || in_array($stored->id, array_map(static fn (Area $above): int => $above->id, $moveTo->chain()->areas), true)) {
                        return self::cannotTake();
                    }
                    $refused = $mayMove === null ? null : $mayMove($contents);
                    if ($refused !== null) {
                        return $refused;
                    }
                    foreach ($contents->areas as $inside) {
                        self::undoneWhereRefused($this->change($inside, new AreaChange(null, true, $moveTo, false, null)));
                    }
                    foreach ($contents->tools as $tool) {
                        self::undoneWhereRefused($this->tools->change($tool, new ToolChange(null, true, $moveTo)));
                    }
                    foreach ($contents->hardware as $piece) {
                        self::undoneWhereRefused($this->hardware->setLocation($piece, $moveTo));
                    }
                    $usesRefused = $moveUses === null ? null : $moveUses($stored, $moveTo, $contents);
                    if ($usesRefused !== null) {
                        throw new RetireRefused($usesRefused);
                    }
                }
                $stored->retired_at = $this->now();
                $stored->save();

                return $stored;
            });
        } catch (RetireRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * An area by its public id, retired or not.
     *
     * @param  string  $publicId  The public id as it arrived.
     */
    public function record(string $publicId): ?Area
    {
        return PublicId::isWellFormed($publicId) ? Area::query()->where('public_id', $publicId)->first() : null;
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
     * The query of every area the list's filters keep, those not retired or the retired ones alone, by name and
     * then by row key, so the order is total. The list as a caller is given it is built on it ({@see AreaList}).
     *
     * @param  ?list<int>  $within  Only these areas, by row key; null for every area.
     * @param  ?Area  $parent  Only the areas directly inside this one; null for any.
     * @param  ?bool  $inService  Only areas in service, or only those out of it, each read up the tree; null for both.
     * @param  bool  $retired  Only the areas retired; false for only those not retired.
     * @return Builder<Area>
     */
    public function listQuery(?array $within, ?Area $parent, ?bool $inService, bool $retired = false): Builder
    {
        $query = $retired ? Area::query()->whereNotNull('areas.retired_at') : Area::query()->whereNull('areas.retired_at');
        if ($within !== null) {
            $within === [] ? $query->whereRaw('false') : $query->whereIn('id', $within);
        }
        if ($parent !== null) {
            $query->where('parent_id', $parent->id);
        }
        if ($inService !== null) {
            $query->whereRaw(($inService ? 'NOT ' : '').AreaTreeSql::markedFrom('areas.id'));
        }

        return $query->orderBy('name')->orderBy('id');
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
     * The refusal of an area retired that something still uses, with no area to take it.
     *
     * @param  AreaRetirement  $contents  What still uses it.
     */
    private static function stillInUse(AreaRetirement $contents): Refusal
    {
        $remaining = array_keys(array_filter([
            'areas inside it' => $contents->areas,
            'tools' => $contents->tools,
            'hardware located at it' => $contents->hardware,
            'coming events held in it' => $contents->comingSessions,
            'coming events whose access opens it' => $contents->sessionAccess,
            'programs whose access opens it' => $contents->programAccess,
            'certifications that belong to it' => $contents->certifications,
        ], static fn (array $records): bool => $records !== []));

        return new Refusal(
            RefusalCode::StillInUse,
            'Something still uses this area. Choose the area that takes it, and delete it again.',
            'Still using the area, and moveTo names no area to take them: '.implode(', ', $remaining).'.',
        );
    }

    /**
     * The refusal of an area to take what is inside that is the area retired or inside it.
     */
    private static function cannotTake(): Refusal
    {
        return new Refusal(
            RefusalCode::UnknownReference,
            'What is inside can\'t move to this area or to an area inside it. Choose another area from the list.',
            'moveTo names the area retired or an area inside it.',
            ['moveTo' => 'Choose another area.'],
        );
    }

    /**
     * A move of one record at retiring that was made, or the refusal that undoes the whole retiring.
     *
     * @param  object  $moved  The record moved, or the refusal of its move.
     *
     * @throws RetireRefused Where the move was refused, a parent the tree does not allow said of `moveTo`.
     */
    private static function undoneWhereRefused(object $moved): void
    {
        if ($moved instanceof Refusal) {
            throw new RetireRefused($moved->code === RefusalCode::ParentNotAllowed ? new Refusal(
                RefusalCode::ParentNotAllowed,
                'The areas inside can\'t move to that area: they would be more than four levels deep. Choose an area with fewer levels above it.',
                'An area inside would be deeper than four levels inside moveTo.',
                ['moveTo' => 'Choose another area.'],
            ) : $moved);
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
