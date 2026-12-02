<?php

declare(strict_types=1);

namespace App\Support\Agreements;

use App\Models\Documents\Document;
use App\Models\People\Person;

/**
 * Whom each of some agreements is asked of, read once for a run (docs/design.md AGR-4, AGR-9): everyone for an
 * agreement for everyone, and the people in its set, as the set stood when it was read, for one for a set. A run
 * over many batches of people asks it here for each batch and reads no set again. Nothing is kept past the run.
 */
final readonly class AgreementReaders
{
    /**
     * @param  array<int, array<int, true>>  $inSet  The row keys of the people in the set of each agreement for a set, by the agreement's row key; an agreement for everyone is not in it.
     */
    public function __construct(private array $inSet) {}

    /**
     * Whether an agreement is asked of a person: always for an agreement it was not read for, which is for everyone.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     */
    public function asked(Person $person, Document $agreement): bool
    {
        return ! isset($this->inSet[$agreement->id]) || isset($this->inSet[$agreement->id][$person->id]);
    }

    /**
     * Of some people, those an agreement is asked of, in their order.
     *
     * @param  list<Person>  $people  The people.
     * @param  Document  $agreement  The agreement.
     * @return list<Person>
     */
    public function among(array $people, Document $agreement): array
    {
        return isset($this->inSet[$agreement->id]) ? array_values(array_filter($people, fn (Person $person): bool => $this->asked($person, $agreement))) : $people;
    }
}
