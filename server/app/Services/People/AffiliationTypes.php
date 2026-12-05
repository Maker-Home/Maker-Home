<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\People\AffiliationTypeState;
use App\Models\People\AffiliationType;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The affiliation types for a lower price (docs/design.md MEM-23, OPS-9): the one place a type is named,
 * renamed, retired, found and listed. Who may do so is the permission function's; each change is audited.
 *
 * No type is made by default: the organization names its own. Two types never differ only by case, held
 * by the database's unique index on the lower-case name and checked first, under a named lock on that
 * name, so of two requests naming one type at once the second is answered that the name is taken. A type
 * is retired and never deleted: a retired type is offered to no new affiliation or discount, and is still found
 * by its id, with its name, so the affiliations and discounts that name it go on showing it.
 */
final readonly class AffiliationTypes
{
    /** The name of the lock a name is taken under. */
    private const string LOCK_PREFIX = 'people.affiliationType:';

    /** How long a name waits for another request taking it, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The moment a type is retired.
     * @param  NamedLock  $locks  The lock a name is taken under.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private NamedLock $locks,
    ) {}

    /**
     * Name a type.
     *
     * @param  string  $name  Its name, as an admin typed it.
     * @return AffiliationType|Refusal A refusal with code `nameTaken` for a name another type has, in any case.
     *
     * @throws \RuntimeException When another request taking the same name holds it past the wait.
     */
    public function create(string $name): AffiliationType|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($name): AffiliationType|Refusal {
            $taken = $this->taken($name, null);
            if ($taken !== null) {
                return $taken;
            }
            $type = new AffiliationType(['name' => $name, 'retired_at' => null]);
            $type->save();

            return $type;
        });
    }

    /**
     * Rename a type, retired or not. A name that is the one it has writes nothing.
     *
     * @param  AffiliationType  $type  The type; it is given the stored values after the change.
     * @param  string  $name  Its new name.
     * @return AffiliationType|Refusal A refusal with code `nameTaken` for a name another type has, in any case.
     *
     * @throws \RuntimeException When another request taking the same name holds it past the wait.
     */
    public function rename(AffiliationType $type, string $name): AffiliationType|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($type, $name): AffiliationType|Refusal {
            $stored = AffiliationType::query()->whereKey($type->id)->lockForUpdate()->firstOrFail();
            $taken = $this->taken($name, $stored->id);
            if ($taken !== null) {
                return $taken;
            }
            $stored->name = $name;
            if ($stored->isDirty()) {
                $stored->save();
            }
            $type->setRawAttributes($stored->getAttributes(), true);

            return $type;
        });
    }

    /**
     * Retire a type now.
     *
     * @param  AffiliationType  $type  The type; it is given the stored values after the change.
     * @return AffiliationType|Refusal A refusal with code `alreadyRetired` for a type retired already, which stays as it is.
     */
    public function retire(AffiliationType $type): AffiliationType|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($type): AffiliationType|Refusal {
            $stored = AffiliationType::query()->whereKey($type->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at !== null) {
                return new Refusal(RefusalCode::AlreadyRetired, 'This affiliation type is retired already.', 'The affiliation type was retired already, and stays as it is.');
            }
            $stored->retired_at = CarbonImmutable::instance($this->clock->now());
            $stored->save();
            $type->setRawAttributes($stored->getAttributes(), true);

            return $type;
        });
    }

    /**
     * A type by its public id, retired or not.
     *
     * @param  string  $publicId  The public id as it arrived.
     */
    public function find(string $publicId): ?AffiliationType
    {
        return AffiliationType::query()->where('public_id', $publicId)->first();
    }

    /**
     * A type by its name, in any case, retired or not; null for none.
     *
     * @param  string  $name  The name.
     */
    public function named(string $name): ?AffiliationType
    {
        return AffiliationType::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
    }

    /**
     * Some types by their row keys, retired ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, AffiliationType> By row key.
     */
    public function byKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $found = [];
        foreach (AffiliationType::query()->whereIn('id', array_values(array_unique($keys)))->get() as $type) {
            $found[$type->id] = $type;
        }

        return $found;
    }

    /**
     * One page of the types, by name, of one state or of every one.
     *
     * @param  ?AffiliationTypeState  $state  The state; null for every type.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<AffiliationType>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(?AffiliationTypeState $state, PageRequest $page): Page|Refusal
    {
        $query = AffiliationType::query()->orderBy('name')->orderBy('id');
        match ($state) {
            AffiliationTypeState::Retired => $query->whereNotNull('retired_at'),
            AffiliationTypeState::Offered => $query->whereNull('retired_at'),
            null => $query,
        };
        /** @var Builder<Model> $query The pager takes any model's query. */
        $found = $this->pager->page($query, $page);

        /** @var Page<AffiliationType>|Refusal */
        return $found;
    }

    /**
     * The refusal of a name another type has in any case, taken under the name's lock for the transaction.
     *
     * @param  string  $name  The name.
     * @param  ?int  $except  The row key of the type being renamed; null for a new one.
     *
     * @throws \RuntimeException When another request taking the same name holds it past the wait.
     */
    private function taken(string $name, ?int $except): ?Refusal
    {
        $lowered = mb_strtolower($name);
        if (! $this->locks->takeForTransaction(self::LOCK_PREFIX.$lowered, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another request taking the same affiliation type name did not finish in time.');
        }
        $query = AffiliationType::query()->whereRaw('lower(name) = ?', [$lowered]);
        if ($except !== null) {
            $query->whereKeyNot($except);
        }

        return $query->exists() ? new Refusal(RefusalCode::NameTaken, 'There is an affiliation type with this name already. Choose another.', 'An affiliation type with this name exists, in any case.', ['name' => 'This name is in use already.']) : null;
    }
}
