<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\People\PersonRecords;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Activity\ActivityType;
use App\Enums\Audit\ChangeActivity;
use App\Enums\AuditAction;
use App\Enums\AuditEntryType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * The change lines of a person's activity (docs/design.md ADM-2, R525, AUD-1, AUD-7, MEM-14): each write
 * to the person's own record, its making, a change of its fields, and a merge of another record into it,
 * read from the audit trail as a read of the trail about the person reads their own record: under their
 * id and the ids of the records merged into theirs. A reading of the record is never a line. Lines at one
 * moment come by the entry's id, the greater first, compared byte by byte.
 *
 * A line names the fields its entry lists, less the record's timestamps and ids, and never a value; who
 * made it; and the key that made it. The person who made it is named by their id, under the person kept
 * where they were merged since, and by their name only to a caller who may see it.
 */
final readonly class ChangeActivitySource implements ActivitySource
{
    /** The field, as the trail names it, that a merge sets on the record merged. */
    private const string MERGED_FIELD = 'mergedIntoPersonId';

    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  PersonRecords  $people  The records merged into the person.
     * @param  VisibleClassesOfMany  $visible  Whose names the caller may see.
     * @param  \Closure(): Caller  $caller  Who is calling now: a source is made once and asked in each request.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PersonRecords $people,
        private VisibleClassesOfMany $visible,
        private \Closure $caller,
    ) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Change;
    }

    /**
     * The permission that shows its lines: reading the audit trail.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemAuditEntryView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function asksReauthentication(): bool
    {
        return false;
    }

    /**
     * The writes to the person's record, counted in one statement.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        return CursorPager::cappedCount($this->entries($person));
    }

    /**
     * The entries of the writes to the person's record and the records merged into it, in no order.
     *
     * @param  Person  $person  The person.
     */
    private function entries(Person $person): Builder
    {
        $ids = [$person->public_id, ...$this->people->mergedInto($person->public_id)];

        return $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
            ->where('record_type', $person->auditRecordType())
            ->whereIn('record_public_id', $ids)
            ->where('type', AuditEntryType::Change->value)
            ->whereIn('action', [AuditAction::Created->value, AuditAction::Updated->value]);
    }

    /**
     * The writes to the person's record that the bound lets through, newest first, at most the limit,
     * in a fixed number of statements: the records merged in, the entries, and the people who made them.
     *
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     *
     * @throws \JsonException When an entry's changes are not JSON.
     */
    #[\Override]
    public function lines(Person $person, ActivityBound $bound, int $limit): array
    {
        $query = $this->entries($person);
        self::bounded($query, $bound);
        /** @var list<object{public_id: string, created_at: string, action: string, actor_person_id: ?string, actor_integration_key_id: ?string, changes: string}> $rows */
        $rows = $query->orderByDesc('created_at')->orderByRaw('public_id COLLATE "C" DESC')->limit($limit)
            ->get(['public_id', 'created_at', 'action', 'actor_person_id', 'actor_integration_key_id', 'changes'])->all();
        if ($rows === []) {
            return [];
        }
        $hidden = self::hiddenFields($person);
        $actors = $this->actors(array_values(array_filter(array_map(static fn (object $row): ?string => $row->actor_person_id, $rows), static fn (?string $id): bool => $id !== null)));
        $lines = [];
        foreach ($rows as $row) {
            $recordId = PublicId::fromText($row->public_id);
            if ($recordId instanceof Refusal) {
                throw new \LogicException('An audit entry has a public id of the wrong shape.');
            }
            /** @var list<array{field: string}> $changes */
            $changes = json_decode($row->changes, true, 8, JSON_THROW_ON_ERROR);
            $fields = array_map(static fn (array $change): string => $change['field'], $changes);
            $facts = ['fields' => implode(',', array_values(array_diff($fields, $hidden)))];
            $actor = $row->actor_person_id === null ? null : $actors[$row->actor_person_id] ?? null;
            if ($actor !== null) {
                $facts['byPersonId'] = $actor['id'];
                if ($actor['name'] !== null) {
                    $facts['by'] = $actor['name'];
                }
            }
            $key = $row->actor_integration_key_id === null ? null : PublicId::fromText($row->actor_integration_key_id);
            $lines[] = new ActivityLine(
                match (true) {
                    $row->action === AuditAction::Created->value => ChangeActivity::Created,
                    in_array(self::MERGED_FIELD, $fields, true) => ChangeActivity::Merged,
                    default => ChangeActivity::Changed,
                },
                (new \DateTimeImmutable($row->created_at))->setTimezone(new \DateTimeZone('UTC')),
                $recordId,
                $facts,
                null,
                $key instanceof PublicId ? $key : null,
            );
        }

        return $lines;
    }

    /**
     * The fields a line leaves out, as the trail names them: the record's timestamps, its row key, its
     * public id and the columns its audit names as references to another row. A line names only the
     * fields a person sets; whether a write was a merge is read before they are left out.
     *
     * @param  Person  $person  The record whose writes are read.
     * @return list<string>
     */
    private static function hiddenFields(Person $person): array
    {
        $columns = [$person->getKeyName(), 'public_id', $person->getCreatedAtColumn(), $person->getUpdatedAtColumn(), ...array_keys($person::auditReferences())];

        return array_values(array_map(Str::camel(...), array_filter($columns, static fn (?string $column): bool => $column !== null)));
    }

    /**
     * The people who made some entries, by the id the trail names them by: each under the person kept
     * where they were merged since, with their name where the caller may see it. Two statements, however
     * many people.
     *
     * @param  list<string>  $ids  The ids the entries name.
     * @return array<string, array{id: string, name: ?string}>
     */
    private function actors(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        /** @var array<string, Person> $named */
        $named = Person::query()->whereIn('public_id', $ids)->get()->keyBy('public_id')->all();
        $keptKeys = array_values(array_unique(array_filter(array_map(static fn (Person $one): ?int => $one->merged_into_person_id, $named), static fn (?int $key): bool => $key !== null)));
        /** @var array<int, Person> $kept */
        $kept = $keptKeys === [] ? [] : Person::query()->whereKey($keptKeys)->get()->keyBy('id')->all();
        $leads = [];
        $people = [];
        foreach ($named as $id => $one) {
            $lead = $one->merged_into_person_id === null ? $one : $kept[$one->merged_into_person_id] ?? $one;
            $leads[(string) $id] = $lead;
            $people[$lead->public_id] = $lead;
        }
        $seen = $this->visible->visibleClassesOfMany(($this->caller)(), array_values($people));
        $actors = [];
        foreach ($leads as $id => $one) {
            $actors[$id] = ['id' => $one->public_id, 'name' => in_array(VisibilityClass::Name, $seen[$one->public_id] ?? [], true) ? $one->display_name : null];
        }

        return $actors;
    }

    /**
     * Keep the query to the entries a bound lets through.
     *
     * @param  Builder  $query  The query; changed in place.
     * @param  ActivityBound  $bound  Where the lines begin.
     */
    private static function bounded(Builder $query, ActivityBound $bound): void
    {
        if ($bound->moment === null) {
            return;
        }
        $moment = $bound->moment->format('Y-m-d H:i:s.uP');
        if ($bound->afterRecordId === null) {
            $query->where('created_at', $bound->momentIncluded ? '<=' : '<', $moment);

            return;
        }
        $after = $bound->afterRecordId->value;
        $query->where(static fn (Builder $older): Builder => $older->where('created_at', '<', $moment)->orWhere(static fn (Builder $same): Builder => $same->where('created_at', '=', $moment)->whereRaw('public_id COLLATE "C" < ?', [$after])));
    }
}
