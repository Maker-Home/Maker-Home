<?php

declare(strict_types=1);

namespace App\Services\IdentityChecks;

use App\Enums\IdentityChecks\IdentityDocumentType;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The identity checks made at orientation (docs/design.md MEM-18, MEM-14): the one place a check is
 * recorded, a person's checks are listed, and a merge moves the people a check names.
 *
 * A check records that a person's identity document was looked at in person, its type, who looked and
 * when, and nothing the document says: no image of the document is taken or kept. It is kept as it was
 * written. The log names a check by its id alone.
 */
final readonly class IdentityChecks
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages a person's checks.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Says that a check was recorded, by its id.
     * @param  KeyColumns  $keyColumns  Writes who looked at it: an admin, or an integration key.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Record that a person's identity document was looked at now. The caller has its actor set.
     *
     * @param  Person  $person  Whose document it was.
     * @param  IdentityDocumentType  $type  The type of document.
     * @param  ActedBy  $checkedBy  Who looked at it: an admin, or the integration key that records it.
     */
    public function record(Person $person, IdentityDocumentType $type, ActedBy $checkedBy): IdentityCheck
    {
        return $this->connections->connection()->transaction(function () use ($person, $type, $checkedBy): IdentityCheck {
            $check = new IdentityCheck([
                'person_id' => $person->id,
                'document_type' => $type,
                ...$this->keyColumns->columns($checkedBy, 'identity_checks', 'checked'),
                'checked_at' => CarbonImmutable::instance($this->clock->now())->utc(),
            ]);
            $check->save();
            $this->log->info('Identity check recorded', ['identityCheckId' => $check->public_id, 'personId' => $person->public_id]);

            return $check;
        });
    }

    /**
     * One page of a person's checks, the newest first.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<IdentityCheck>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = IdentityCheck::query()->where('person_id', $person->id)->orderByDesc('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return new Page(array_values(array_filter($found->items, static fn (mixed $check): bool => $check instanceof IdentityCheck)), $found->nextCursor);
    }

    /**
     * When each of some people's latest ID check was made, in one read: the one answer to whether a person's
     * ID check is on record (CERT-15, MEM-18). Only a check of a government ID counts, never a check of
     * the document that shows an address alone, and never a check whose checker is the person checked, as a merge of two records of
     * one person can leave: nobody checks their own ID. A check an integration key recorded counts as an
     * admin's does. A check on record holds for good, so a person with
     * any that counts is checked.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, CarbonImmutable> By person's row key; a person with no check that counts is left out.
     */
    public function latestOf(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $latest = [];
        $types = array_map(static fn (IdentityDocumentType $type): string => $type->value, IdentityDocumentType::governmentIds());
        foreach (IdentityCheck::query()->whereIn('person_id', array_values(array_unique($personKeys)))->whereIn('document_type', $types)->where(static function (Builder $query): void {
            $query->whereNull('checked_by_person_id')->orWhereColumn('checked_by_person_id', '<>', 'person_id');
        })->orderBy('person_id')->orderBy('checked_at')->orderBy('id')->get() as $check) {
            $latest[$check->person_id] = $check->checked_at;
        }

        return $latest;
    }

    /**
     * The people who made some checks, in one read; a check an integration key recorded names none.
     *
     * @param  list<IdentityCheck>  $checks  The checks.
     * @return array<int, Person> Each person by their row key.
     */
    public function checkersOf(array $checks): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (IdentityCheck $check): ?int => $check->checked_by_person_id, $checks), static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        $people = [];
        foreach (Person::query()->whereKey($keys)->get() as $person) {
            $people[$person->id] = $person;
        }

        return $people;
    }

    /**
     * The person whose document a check was, and the person who checked it; none where an integration key
     * recorded it.
     *
     * @param  IdentityCheck  $check  The check.
     * @return array{0: Person, 1: ?Person}
     *
     * @throws \LogicException When either is not on file, which a check never allows.
     */
    public function peopleOf(IdentityCheck $check): array
    {
        $people = Person::query()->whereKey($check->checked_by_person_id === null ? [$check->person_id] : [$check->person_id, $check->checked_by_person_id])->get()->keyBy('id');
        $person = $people->get($check->person_id);
        $checkedBy = $check->checked_by_person_id === null ? null : $people->get($check->checked_by_person_id);
        if (! $person instanceof Person || ($check->checked_by_person_id !== null && ! $checkedBy instanceof Person)) {
            throw new \LogicException('A check names a person and a checker on file.');
        }

        return [$person, $checkedBy];
    }

    /**
     * Move each check that names the person a merge merges away, as the person checked or as the one who
     * checked, to the person kept, through the audit path (MEM-14).
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (IdentityCheck::personColumns() as $column) {
            foreach (IdentityCheck::query()->where($column, $merge->from->id)->orderBy('id')->get() as $check) {
                $check->movePersonReference($column, $merge);
            }
        }
    }
}
