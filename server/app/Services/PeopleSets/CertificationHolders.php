<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetOfRecords;
use App\Contracts\PeopleSets\PeopleSetWhileRenewable;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The holders of one certification (docs/design.md MSG-3, CNT-1, CERT-6): a person whose holding of it
 * counts at the moment, current or due for renewal, as the certifications part works it out; an expired,
 * lapsed or revoked holding does not. Read for a document (CNT-7), it holds an expired holding too, while
 * it can still be renewed, and never a lapsed or revoked one. It is chosen with a certification on record
 * that is not deleted, and a certification not on record holds nobody.
 */
final readonly class CertificationHolders implements PeopleSetOfRecords, PeopleSetWhileRenewable
{
    /**
     * @param  CertificationHoldings  $holdings  Whose holding counts, or can still be renewed, now or at a moment.
     */
    public function __construct(private CertificationHoldings $holdings) {}

    /**
     * The set of a certification's holders.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::CertificationHolders;
    }

    /**
     * Whether the person's holding of the certification counted at the moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The certification's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        return $this->holds($person, $recordId, $at, false);
    }

    /**
     * Whether the person's holding of the certification could still be renewed at the moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The certification's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function containsWhileRenewable(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        return $this->holds($person, $recordId, $at, true);
    }

    /**
     * Which of some certifications the person's holding of could still be renewed at the moment, as
     * {@see containsWhileRenewable()} answers it for one, the longer reading a document's set takes: the
     * certifications read in one statement and the person's holdings of them in the statements one person's take.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $recordIds  The certifications' public ids.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string>
     */
    #[\Override]
    public function listRecordsContaining(Person $person, array $recordIds, \DateTimeImmutable $at): array
    {
        $ids = $recordIds === [] ? [] : array_map(strval(...), Certification::query()->whereIn('public_id', $recordIds)->pluck('public_id', 'id')->all());
        if ($ids === []) {
            return [];
        }
        $records = $this->holdings->recordsOf([$person->id], array_keys($ids))[$person->id] ?? [];

        return array_map(static fn (int $key): string => $ids[$key], array_values(array_intersect($this->holdings->renewableAt($records, $at), array_keys($ids))));
    }

    /**
     * The set is chosen with a certification that is on record and not deleted.
     *
     * @param  ?string  $recordId  The certification's public id.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
    {
        $certification = $this->certification($recordId);

        return $certification !== null && $certification->retired_at === null;
    }

    /**
     * Everyone whose holding of the certification counts now, in two statements.
     *
     * @param  ?string  $recordId  The certification's public id.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        $certification = $this->certification($recordId);

        return $certification === null ? [] : self::peopleIn($this->holdings->holdersNow($certification->id));
    }

    /**
     * Everyone whose holding of the certification can still be renewed now, in two statements.
     *
     * @param  ?string  $recordId  The certification's public id.
     * @return list<Person>
     */
    #[\Override]
    public function listPeopleWhileRenewable(?string $recordId): array
    {
        $certification = $this->certification($recordId);

        return $certification === null ? [] : self::peopleIn($this->holdings->holdersWhileRenewable($certification->id));
    }

    /**
     * The names of the certifications some ids name, in one statement.
     *
     * @param  list<string>  $recordIds  The certifications' public ids.
     * @return array<string, string> The name, by the public id.
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        return $recordIds === [] ? [] : array_map(strval(...), Certification::query()->whereIn('public_id', $recordIds)->pluck('name', 'public_id')->all());
    }

    /**
     * Whether the person's holding of the certification stood at the moment as one reading of the set asks.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The certification's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  bool  $whileRenewable  True to read it while it can still be renewed; false for while it counts.
     */
    private function holds(Person $person, ?string $recordId, \DateTimeImmutable $at, bool $whileRenewable): bool
    {
        $certification = $this->certification($recordId);
        if ($certification === null) {
            return false;
        }
        $records = $this->holdings->recordsOf([$person->id], [$certification->id])[$person->id] ?? [];
        $held = $whileRenewable ? $this->holdings->renewableAt($records, $at) : $this->holdings->countingAt($records, $at);

        return in_array($certification->id, $held, true);
    }

    /**
     * The people a query of row keys names, a person merged into another left out, in the order they were
     * first recorded.
     *
     * @param  QueryBuilder  $holders  The query of their row keys.
     * @return list<Person>
     */
    private static function peopleIn(QueryBuilder $holders): array
    {
        return array_values(Person::query()->whereIn('id', $holders)->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * The certification a set names, by its public id; null for one not on record.
     *
     * @param  ?string  $recordId  The certification's public id.
     */
    private function certification(?string $recordId): ?Certification
    {
        return $recordId === null ? null : Certification::query()->where('public_id', $recordId)->first();
    }
}
