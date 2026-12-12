<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\Minors;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PlanChildren;
use App\Enums\People\StatedAge;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Support\People\AgeOnRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Whether a person is under 18 for an agreement's rule (docs/design.md AGR-8, MEM-22), in the order
 * {@see Minors} states: the date of birth, else the age the person stated, else the band a plan added them
 * as by their place in a household now, which makes them under 18 where it is a child's band. While the
 * stated age's migration is pending nobody has one, and the band is read in its place.
 */
final readonly class MinorService implements Minors
{
    /** The age a person is an adult at. */
    private const int ADULT_AGE = PersonAgeService::ADULT_AGE;

    /**
     * @param  PersonAges  $ages  A person's age on a day, by the date of birth.
     * @param  PlanChildren  $children  Whether a band a plan added a person as is a child's.
     * @param  ClockInterface  $clock  The time now.
     * @param  StatedAgeColumn  $statedAge  Whether people keep a stated age yet.
     */
    public function __construct(
        private PersonAges $ages,
        private PlanChildren $children,
        private ClockInterface $clock,
        private StatedAgeColumn $statedAge,
    ) {}

    /**
     * What is on record of each person's age.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, AgeOnRecord>
     */
    #[\Override]
    public function getAgesOnRecordByPerson(array $people): array
    {
        $unsaid = [];
        foreach ($people as $person) {
            if ($person->date_of_birth === null && $person->statedAge() === null) {
                $unsaid[$person->id] = true;
            }
        }
        $bands = [];
        if ($unsaid !== []) {
            foreach (HouseholdMember::query()->whereIn('person_id', array_keys($unsaid))->whereNull('last_day')->whereNotNull('added_as_age_band')->get(['person_id', 'added_as_age_band']) as $place) {
                $bands[$place->person_id] = (int) $place->added_as_age_band;
            }
        }
        $ages = [];
        foreach ($people as $person) {
            $stated = $person->date_of_birth === null ? $person->statedAge() : null;
            $band = $bands[$person->id] ?? null;
            $ages[$person->id] = new AgeOnRecord($person, match (true) {
                $stated !== null => $stated === StatedAge::Under18,
                $band !== null => $this->children->isChildBand($band),
                default => null,
            });
        }

        return $ages;
    }

    /**
     * What is on record of one person's age.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getAgeOnRecord(Person $person): AgeOnRecord
    {
        return $this->getAgesOnRecordByPerson([$person])[$person->id];
    }

    /**
     * Whether under 18 at a moment.
     *
     * @param  AgeOnRecord  $age  What is on record.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function isUnder18OnDate(AgeOnRecord $age, \DateTimeImmutable $at): bool
    {
        $years = $this->ages->getAgeOnDate($age->person, $at);
        if ($years !== null) {
            return $years < self::ADULT_AGE;
        }

        return $age->savedUnder18 === true;
    }

    /**
     * Narrow to those who may be under 18 now: a date of birth less than 18 years before today, in the
     * organization's days; or none, and a stated age of under 18; or none of either, and a place a plan
     * gave in a band, whose band {@see isUnder18OnDate()} then judges.
     *
     * @param  Builder<Person>  $people  The query.
     * @return Builder<Person>
     */
    #[\Override]
    public function scopeMaybeUnder18(Builder $people): Builder
    {
        $eighteenYearsAgo = CarbonImmutable::instance($this->ages->today())->subYearsNoOverflow(self::ADULT_AGE)->format('Y-m-d');
        $stated = $this->statedAge->isThere();

        return $people->where(static function (Builder $query) use ($eighteenYearsAgo, $stated): void {
            $query->where('people.date_of_birth', '>', $eighteenYearsAgo)
                ->orWhere(static function (Builder $saved) use ($stated): void {
                    $saved->whereNull('people.date_of_birth')->where(static function (Builder $either) use ($stated): void {
                        if ($stated) {
                            $either->where('people.stated_age', StatedAge::Under18->value);
                        }
                        $either->orWhere(static function (Builder $band) use ($stated): void {
                            if ($stated) {
                                $band->whereNull('people.stated_age');
                            }
                            $band->whereExists(static function (QueryBuilder $places): void {
                                $places->selectRaw('1')->from('household_members')->whereColumn('household_members.person_id', 'people.id')
                                    ->whereNull('household_members.last_day')->whereNotNull('household_members.added_as_age_band');
                            });
                        });
                    });
                });
        });
    }

    /**
     * Whether under 18 now.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isUnder18(Person $person): bool
    {
        return $this->isUnder18OnDate($this->getAgeOnRecord($person), $this->clock->now());
    }
}
