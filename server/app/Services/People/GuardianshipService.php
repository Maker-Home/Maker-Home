<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Guardianship;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Contract\AtMost;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * Guardians on record (AGE-8): the one place a guardian is tied to a child or untied,
 * and the one answer to who a person's guardians and children are. A guardian's adulthood is read from a
 * recorded date of birth through {@see PersonAges}, never assumed. Whether the child is under 18 is
 * {@see Minors}' answer: the date of birth, else the age saved on them, else the band a plan added them as.
 * A tie is answered on both sides only while the child is under 18 by it, so both sides empty by
 * themselves on the eighteenth birthday, when a saved age is cleared or set to adult, or when the place a
 * plan's band came from ends (AGE-7), and the row stays as history. Each change first reads both people's rows under a
 * lock, so a tie is never made to a person merged into another ({@see RecordGone}) and two ties of one
 * child take turns: the second finds the first and changes nothing.
 */
final readonly class GuardianshipService implements GuardianshipRepository
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  PersonAges  $ages  Who is an adult by a recorded date of birth.
     * @param  Minors  $minors  Who is under 18.
     * @param  UnmergedPeople  $standing  Checks both people still stand, under a lock.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PersonAges $ages,
        private Minors $minors,
        private UnmergedPeople $standing,
        private ClockInterface $clock,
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
     * Tie the payer of a plan to a child they add to it, while the child has no age on record or is under 18
     * by the one they have.
     *
     * @param  Person  $guardian  The payer.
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
     * @param  bool  $withoutAge  Whether a child with no age on record is tied.
     *
     * @throws RecordGone When either was merged into another person.
     */
    private function tieChecked(Person $guardian, Person $person, bool $withoutAge): true|Refusal
    {
        if ($guardian->id === $person->id) {
            return new Refusal(RefusalCode::SameRecord, 'A person is not their own guardian.', 'The guardian and the person are one record.');
        }

        return $this->connections->connection()->transaction(function () use ($guardian, $person, $withoutAge): true|Refusal {
            $this->standing->hold($person, $guardian);
            if (! $this->ages->isKnownAdult($guardian)) {
                return new Refusal(RefusalCode::GuardianNotAdult, 'A guardian must be 18 or older, by a recorded date of birth.', 'The guardian has no recorded date of birth that makes them 18 or older.');
            }
            $age = $this->minors->getAgeOnRecord($person);
            if (! $this->minors->isUnder18OnDate($age, $this->clock->now()) && ! ($withoutAge && ! $age->isKnown())) {
                return new Refusal(RefusalCode::NotUnder18, 'A guardian is recorded only for a person under 18.', 'The person is not under 18 by their date of birth or the age saved on them.');
            }
            if ($this->tie($guardian, $person) === null) {
                if (Guardianship::query()->where('person_id', $person->id)->count() >= AtMost::MOST_IN_RECORD) {
                    return new Refusal(RefusalCode::InvalidArgument, 'A person can have at most '.AtMost::MOST_IN_RECORD.' guardians. Remove one before you add another.', 'The person has '.AtMost::MOST_IN_RECORD.' guardians on record, the most a person has.');
                }
                if (Guardianship::query()->where('guardian_person_id', $guardian->id)->count() >= AtMost::MOST_IN_RECORD) {
                    return new Refusal(RefusalCode::InvalidArgument, 'A guardian can have at most '.AtMost::MOST_IN_RECORD.' children on record. Remove one before you add another.', 'The guardian has '.AtMost::MOST_IN_RECORD.' children on record, the most a guardian has.');
                }
                (new Guardianship(['guardian_person_id' => $guardian->id, 'person_id' => $person->id]))->save();
            }

            return true;
        });
    }

    /**
     * Untie a guardian.
     *
     * @param  Person  $person  The child.
     *
     * @throws RecordGone When either was merged into another person.
     */
    #[\Override]
    public function remove(Person $guardian, Person $person): bool
    {
        return $this->connections->connection()->transaction(function () use ($guardian, $person): bool {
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
     * @return list<Person>
     */
    #[\Override]
    public function getGuardians(Person $person): array
    {
        if (! $this->minors->isUnder18($person)) {
            return [];
        }
        $ids = Guardianship::query()->where('person_id', $person->id)->pluck('guardian_person_id')->all();

        return $this->people($ids);
    }

    /**
     * The guardians on record of each of some people under 18, whether each is under 18 read for them all
     * at once.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<Person>>
     */
    #[\Override]
    public function getGuardiansByPerson(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $ages = $this->minors->getAgesOnRecordByPerson($people);
        $now = $this->clock->now();
        $minors = array_values(array_map(static fn (Person $person): int => $person->id, array_filter($people, fn (Person $person): bool => isset($ages[$person->id]) && $this->minors->isUnder18OnDate($ages[$person->id], $now))));
        if ($minors === []) {
            return [];
        }
        $children = [];
        foreach (Guardianship::query()->whereIn('person_id', $minors)->get(['person_id', 'guardian_person_id']) as $tie) {
            $children[$tie->guardian_person_id][] = $tie->person_id;
        }
        $of = [];
        foreach ($this->people(array_keys($children)) as $guardian) {
            foreach ($children[$guardian->id] ?? [] as $child) {
                $of[$child][] = $guardian;
            }
        }

        return $of;
    }

    /**
     * The children under 18 a person is a guardian of, whether each is under 18 read for them all at once.
     *
     * @return list<Person>
     */
    #[\Override]
    public function getChildren(Person $guardian): array
    {
        return $this->getChildrenByGuardian([$guardian])[$guardian->id] ?? [];
    }

    /**
     * The children under 18 each of some people is a guardian of, by name: the ties, the children and
     * whether each is under 18 read once for all of them.
     *
     * @param  list<Person>  $guardians  The people.
     * @return array<int, list<Person>> By the people's row keys.
     */
    #[\Override]
    public function getChildrenByGuardian(array $guardians): array
    {
        if ($guardians === []) {
            return [];
        }
        $guardiansOf = [];
        foreach (Guardianship::query()->whereIn('guardian_person_id', array_map(static fn (Person $guardian): int => $guardian->id, $guardians))->get(['person_id', 'guardian_person_id']) as $tie) {
            $guardiansOf[$tie->person_id][] = $tie->guardian_person_id;
        }
        $children = $this->people(array_keys($guardiansOf));
        $ages = $this->minors->getAgesOnRecordByPerson($children);
        $now = $this->clock->now();
        $of = [];
        foreach ($children as $child) {
            if (! $this->minors->isUnder18OnDate($ages[$child->id], $now)) {
                continue;
            }
            foreach ($guardiansOf[$child->id] as $guardianKey) {
                $of[$guardianKey][] = $child;
            }
        }

        return $of;
    }

    /**
     * The tie between two people, if there is one.
     *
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

    /**
     * Whether any guardian is tied to a person on record, whatever their age reads now.
     */
    #[\Override]
    public function hasGuardianOnRecord(Person $person): bool
    {
        return Guardianship::query()->where('person_id', $person->id)->exists();
    }
}
