<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Violations\Violation;
use App\Models\Violations\ViolationType;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Violations\ViolationTypeFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The catalogue of violation types (docs/design.md VIO-1): made, changed and retired by an admin, and read by
 * the forms that record a violation, which offer only the types not retired. A name is unique among the types
 * not retired, in any case, taken under a lock of its own so that two requests do not take it at once. A
 * change to a type changes nothing recorded: each violation keeps its own copy of what it needs.
 */
final readonly class ViolationTypes
{
    /** The name of the lock a name is taken under. */
    private const string LOCK_PREFIX = 'violations.violationType:';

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
     * Make a type. The caller has checked each field's bounds; a field left out takes its start: no
     * description, the person told, and no usual consequence.
     *
     * @param  string  $name  Its name.
     * @param  int  $points  Its points.
     * @param  int  $countsForDays  How many days a violation of it counts.
     * @param  ViolationTypeFields  $rest  The description, whether the person is told and what usually follows.
     * @return ViolationType|Refusal A refusal with code `nameTaken` for a name another type not retired has, in any case.
     *
     * @throws \RuntimeException When another request taking the same name holds it past the wait.
     */
    public function create(string $name, int $points, int $countsForDays, ViolationTypeFields $rest): ViolationType|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($name, $points, $countsForDays, $rest): ViolationType|Refusal {
            $taken = $this->taken($name, null);
            if ($taken !== null) {
                return $taken;
            }
            $type = new ViolationType([
                'name' => $name,
                'description' => self::orNull($rest->description),
                'points' => $points,
                'counts_for_days' => $countsForDays,
                'person_is_told' => $rest->personIsTold ?? true,
                'usual_consequence' => self::orNull($rest->usualConsequence),
                'retired_at' => null,
            ]);
            $type->save();

            return $type;
        });
    }

    /**
     * Change a type, retired or not: the fields sent, and nothing recorded.
     *
     * @param  ViolationType  $type  The type; it is given the stored values after the change.
     * @param  ViolationTypeFields  $fields  The fields sent.
     * @return ViolationType|Refusal A refusal with code `nameTaken` for a name another type not retired has, in any case.
     *
     * @throws \RuntimeException When another request taking the same name holds it past the wait.
     */
    public function change(ViolationType $type, ViolationTypeFields $fields): ViolationType|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($type, $fields): ViolationType|Refusal {
            $stored = ViolationType::query()->whereKey($type->id)->lockForUpdate()->firstOrFail();
            if ($fields->name !== null && $stored->retired_at === null) {
                $taken = $this->taken($fields->name, $stored->id);
                if ($taken !== null) {
                    return $taken;
                }
            }
            if ($fields->name !== null) {
                $stored->name = $fields->name;
            }
            if ($fields->description !== null) {
                $stored->description = self::orNull($fields->description);
            }
            if ($fields->points !== null) {
                $stored->points = $fields->points;
            }
            if ($fields->countsForDays !== null) {
                $stored->counts_for_days = $fields->countsForDays;
            }
            if ($fields->personIsTold !== null) {
                $stored->person_is_told = $fields->personIsTold;
            }
            if ($fields->usualConsequence !== null) {
                $stored->usual_consequence = self::orNull($fields->usualConsequence);
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            $type->setRawAttributes($stored->getAttributes(), true);

            return $type;
        });
    }

    /**
     * Retire a type now: it is offered on no form, and the violations of it keep it.
     *
     * @param  ViolationType  $type  The type; it is given the stored values after the change.
     * @return ViolationType|Refusal A refusal with code `alreadyRetired` for a type retired already, which stays as it is.
     */
    public function retire(ViolationType $type): ViolationType|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($type): ViolationType|Refusal {
            $stored = ViolationType::query()->whereKey($type->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at !== null) {
                return new Refusal(RefusalCode::AlreadyRetired, 'This violation type is retired already.', 'The violation type was retired already, and stays as it is.');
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
    public function find(string $publicId): ?ViolationType
    {
        return ViolationType::query()->where('public_id', $publicId)->first();
    }

    /**
     * A type not retired by its name, in any case; null for none.
     *
     * @param  string  $name  The name.
     */
    public function named(string $name): ?ViolationType
    {
        return ViolationType::query()->whereNull('retired_at')->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
    }

    /**
     * Whether any violation of a type is on record.
     *
     * @param  ViolationType  $type  The type.
     */
    public function inUse(ViolationType $type): bool
    {
        return Violation::query()->where('violation_type_id', $type->id)->exists();
    }

    /**
     * Some types by their row keys, retired ones included.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, ViolationType> By row key.
     */
    public function byKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $found = [];
        foreach (ViolationType::query()->whereIn('id', array_values(array_unique($keys)))->get() as $type) {
            $found[$type->id] = $type;
        }

        return $found;
    }

    /**
     * One page of the types, by name: those offered, or the retired ones alone.
     *
     * @param  bool  $retired  Only the retired types; false for those offered.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ViolationType>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(bool $retired, PageRequest $page): Page|Refusal
    {
        $query = ViolationType::query()->orderBy('name')->orderBy('id');
        $retired ? $query->whereNotNull('retired_at') : $query->whereNull('retired_at');
        /** @var Builder<Model> $query The pager takes any model's query. */
        $found = $this->pager->page($query, $page);

        /** @var Page<ViolationType>|Refusal */
        return $found;
    }

    /**
     * A text kept as it was sent, or null for one cleared.
     *
     * @param  ?string  $text  The text; null or empty for none.
     */
    private static function orNull(?string $text): ?string
    {
        return $text === null || $text === '' ? null : $text;
    }

    /**
     * The refusal of a name another type not retired has in any case, taken under the name's lock for the transaction.
     *
     * @param  string  $name  The name.
     * @param  ?int  $except  The row key of the type being changed; null for a new one.
     *
     * @throws \RuntimeException When another request taking the same name holds it past the wait.
     */
    private function taken(string $name, ?int $except): ?Refusal
    {
        $lowered = mb_strtolower($name);
        if (! $this->locks->acquireForTransaction(self::LOCK_PREFIX.$lowered, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new \RuntimeException('Another request taking the same violation type name did not finish in time.');
        }
        $query = ViolationType::query()->whereNull('retired_at')->whereRaw('lower(name) = ?', [$lowered]);
        if ($except !== null) {
            $query->whereKeyNot($except);
        }

        return $query->exists() ? new Refusal(RefusalCode::NameTaken, 'There is a violation type with this name already. Choose another.', 'A violation type not retired has this name, in any case.', ['name' => 'This name is in use already.']) : null;
    }
}
