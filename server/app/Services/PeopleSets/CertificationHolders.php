<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSet;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;

/**
 * The holders of one certification (docs/design.md MSG-3, CNT-1, CERT-6): a person whose holding of it
 * counts at the moment, current or due for renewal, as the certifications part works it out; an expired,
 * lapsed or revoked holding does not. It is chosen with a certification on record that is not deleted, and
 * a certification not on record holds nobody.
 */
final readonly class CertificationHolders implements PeopleSet
{
    /**
     * @param  CertificationHoldings  $holdings  Whose holding counts, now or at a moment.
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
        $certification = $this->certification($recordId);
        if ($certification === null) {
            return false;
        }
        $records = $this->holdings->recordsOf([$person->id], [$certification->id])[$person->id] ?? [];

        return in_array($certification->id, $this->holdings->countingAt($records, $at), true);
    }

    /**
     * The set is chosen with a certification that is on record and not deleted.
     *
     * @param  ?string  $recordId  The certification's public id.
     */
    #[\Override]
    public function choosable(?string $recordId): bool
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
    public function people(?string $recordId): array
    {
        $certification = $this->certification($recordId);
        if ($certification === null) {
            return [];
        }

        return array_values(Person::query()->whereIn('id', $this->holdings->holdersNow($certification->id))->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * The names of the certifications some ids name, in one statement.
     *
     * @param  list<string>  $recordIds  The certifications' public ids.
     * @return array<string, string> The name, by the public id.
     */
    #[\Override]
    public function recordNames(array $recordIds): array
    {
        return $recordIds === [] ? [] : array_map(strval(...), Certification::query()->whereIn('public_id', $recordIds)->pluck('name', 'public_id')->all());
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
