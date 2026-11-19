<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Guardianship;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * Guardians on record (docs/design.md AGE-8): the one place a guardian is tied to a child or untied,
 * and the one answer to who a person's guardians and children are. Adulthood and being under 18 are
 * read from recorded dates of birth through {@see PersonAges}, never assumed, and a tie is answered on
 * both sides only while the child is under 18, so both sides empty on the eighteenth birthday by
 * themselves (AGE-7) and the row stays as history. Each change first reads both people's rows under a
 * lock, so a tie is never made to a person merged into another ({@see RecordGone}) and two ties of one
 * child take turns: the second finds the first and changes nothing.
 */
final readonly class GuardianshipService implements Guardianships
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  PersonAges  $ages  Who is an adult and who is under 18.
     * @param  StandingPeople  $standing  Checks both people still stand, under a lock.
     */
    public function __construct(
        private ConnectionInterface $database,
        private PersonAges $ages,
        private StandingPeople $standing,
    ) {}

    /**
     * Tie a guardian to a child.
     *
     * @param  Person  $guardian  The adult.
     * @param  Person  $person  The child.
     *
     * @throws RecordGone When either was merged into another person.
     */
    #[\Override]
    public function add(Person $guardian, Person $person): true|Refusal
    {
        return $this->tieChecked($guardian, $person, false);
    }

    /**
     * Tie the payer of a plan to a child they add to it, while the child has no date of birth on record or is
     * under 18 by the one they have.
     *
     * @param  Person  $guardian  The payer.
     * @param  Person  $child  The child.
     *
     * @throws RecordGone When either was merged into another person.
     */
    #[\Override]
    public function addPlanChild(Person $guardian, Person $child): true|Refusal
    {
        return $this->tieChecked($guardian, $child, true);
    }

    /**
     * Tie a guardian to a child once the two are checked.
     *
     * @param  Person  $guardian  The adult.
     * @param  Person  $person  The child.
     * @param  bool  $withoutDateOfBirth  Whether a child with no date of birth on record is tied.
     *
     * @throws RecordGone When either was merged into another person.
     */
    private function tieChecked(Person $guardian, Person $person, bool $withoutDateOfBirth): true|Refusal
    {
        if ($guardian->id === $person->id) {
            return new Refusal(RefusalCode::SameRecord, 'A person is not their own guardian.', 'The guardian and the person are one record.');
        }

        return $this->database->transaction(function () use ($guardian, $person, $withoutDateOfBirth): true|Refusal {
            $this->standing->hold($person, $guardian);
            if (! $this->ages->isKnownAdult($guardian)) {
                return new Refusal(RefusalCode::GuardianNotAdult, 'A guardian must be 18 or older, by a recorded date of birth.', 'The guardian has no recorded date of birth that makes them 18 or older.');
            }
            if (! $this->ages->isKnownUnder18($person) && ! ($withoutDateOfBirth && $this->ages->age($person) === null)) {
                return new Refusal(RefusalCode::NotUnder18, 'A guardian is recorded only for a person under 18, by a recorded date of birth.', 'The person has no recorded date of birth that makes them under 18.');
            }
            if ($this->tie($guardian, $person) === null) {
                (new Guardianship(['guardian_person_id' => $guardian->id, 'person_id' => $person->id]))->save();
            }

            return true;
        });
    }

    /**
     * Untie a guardian.
     *
     * @param  Person  $guardian  The guardian.
     * @param  Person  $person  The child.
     *
     * @throws RecordGone When either was merged into another person.
     */
    #[\Override]
    public function remove(Person $guardian, Person $person): bool
    {
        return $this->database->transaction(function () use ($guardian, $person): bool {
            $this->standing->hold($person, $guardian);
            $tie = $this->tie($guardian, $person);
            if ($tie === null) {
                return false;
            }
            $tie->delete();

            return true;
        });
    }

    /**
     * The guardians on record, while the person is under 18.
     *
     * @param  Person  $person  The person.
     * @return list<Person>
     */
    #[\Override]
    public function guardiansOf(Person $person): array
    {
        if (! $this->ages->isKnownUnder18($person)) {
            return [];
        }
        $ids = Guardianship::query()->where('person_id', $person->id)->pluck('guardian_person_id')->all();

        return $this->people($ids);
    }

    /**
     * The children under 18 a person is a guardian of.
     *
     * @param  Person  $guardian  The guardian.
     * @return list<Person>
     */
    #[\Override]
    public function childrenOf(Person $guardian): array
    {
        $ids = Guardianship::query()->where('guardian_person_id', $guardian->id)->pluck('person_id')->all();

        return array_values(array_filter($this->people($ids), $this->ages->isKnownUnder18(...)));
    }

    /**
     * The tie between two people, if there is one.
     *
     * @param  Person  $guardian  The guardian.
     * @param  Person  $person  The child.
     */
    private function tie(Person $guardian, Person $person): ?Guardianship
    {
        return Guardianship::query()->where('guardian_person_id', $guardian->id)->where('person_id', $person->id)->first();
    }

    /**
     * The people who stand among some row keys, by name.
     *
     * @param  array<array-key, mixed>  $ids  Row keys of people.
     * @return list<Person>
     */
    private function people(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(Person::query()->whereKey($ids)->whereNull('merged_into_person_id')->orderBy('display_name')->orderBy('id')->get()->all());
    }
}
