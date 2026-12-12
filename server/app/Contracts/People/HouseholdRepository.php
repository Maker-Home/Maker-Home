<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;

/**
 * Households (docs/design.md MEM-2, MEM-17): people paid for together by one payer, who is one of them.
 * A person is in at most one at a time. Each place is kept with its first and last day, so who was in a
 * household on any day is answered, the organization's days. A household's size limit is its plan's, and adding a person to a plan is
 * the memberships part's, which calls this. A change about a person merged into another writes nothing
 * and throws {@see RecordGone}, which the operation answers as not found.
 */
interface HouseholdRepository
{
    /**
     * Make a household of one, its payer.
     *
     * @param  Person  $payer  Who pays.
     * @param  ?string  $startDate  The first day of the payer's place, `Y-m-d`, for a household an import
     *                              brings with its past; null for today. A day after today is today, and
     *                              one before the last day of the payer's last place is that last day.
     * @return Household|Refusal A refusal with code `householdConflict` when the payer is in a household.
     */
    public function create(Person $payer, ?string $startDate = null): Household|Refusal;

    /**
     * Add a person to a household.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  The person.
     * @param  ?string  $startDate  The first day of their place, `Y-m-d`, held as {@see create()} holds it; null for today.
     * @return true|Refusal A refusal with code `householdConflict` when the person is in another one.
     */
    public function add(Household $household, Person $person, ?string $startDate = null): true|Refusal;

    /**
     * Give a person a place on a plan's household from today, as its payer added them (MEM-2, D271): the
     * place keeps the age band they were added as, which is never their age (AGE-1) and says whether they are
     * under 18 for an agreement only where no date of birth and no stated age is on record (AGR-8), and who
     * added them.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  The person.
     * @param  int  $ageBand  The age the band they were added as starts at.
     * @param  ActedBy  $by  Who added them: the payer, an admin acting for them, or an integration key.
     * @return true|Refusal A refusal with code `householdConflict` when the person is in a household already, this one included.
     */
    public function addToPlan(Household $household, Person $person, int $ageBand, ActedBy $by): true|Refusal;

    /**
     * Note that a link to set up a person's own sign-in was asked for, the first time it is (D273); a
     * place that has it noted already is left as it is.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  The person, who has a place in it now.
     */
    public function noteLinkAsked(Household $household, Person $person): void;

    /**
     * The places held now in each of some households, by the households' row keys: each a place's person
     * key, the age band they were added as and when a link to set up their sign-in was first asked for.
     *
     * @param  list<int>  $householdKeys  The households' row keys.
     * @return array<int, list<HouseholdMember>>
     */
    public function getMembersByHousehold(array $householdKeys): array;

    /**
     * The place a person holds now, in whatever household; null where they hold none.
     *
     * @param  Person  $person  The person.
     */
    public function findMember(Person $person): ?HouseholdMember;

    /**
     * Take a person out of a household.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  The person.
     * @return true|Refusal A refusal: `stillDependedOn` for the payer, who is replaced first;
     *                      `unknownReference` for a person not in it.
     */
    public function remove(Household $household, Person $person): true|Refusal;

    /**
     * Close a household whose only person is its payer, as when the group it follows at an import source
     * is gone: the payer's place is closed with today as its last day, and the household holds nobody
     * from then on. It is kept, with its places, so who was in it on any day is still answered.
     *
     * @param  Household  $household  The household.
     * @return true|Refusal A refusal with code `stillDependedOn` while anyone but the payer is in it.
     */
    public function close(Household $household): true|Refusal;

    /**
     * Make another of its people the payer.
     *
     * @param  Household  $household  The household.
     * @param  Person  $payer  The new payer.
     * @return true|Refusal A refusal with code `unknownReference` for a person not in it.
     */
    public function changePayer(Household $household, Person $payer): true|Refusal;

    /**
     * A household by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Household;

    /**
     * The household a person is in, or null.
     *
     * @param  Person  $person  The person.
     */
    public function findForPerson(Person $person): ?Household;

    /**
     * The household each of some people is in, as {@see findForPerson()} answers for one, in a fixed number of reads.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, Household> By the people's row keys; a person in none is not there.
     */
    public function getByPerson(array $people): array;

    /**
     * Who pays for a household.
     *
     * @param  Household  $household  The household.
     */
    public function getPayer(Household $household): Person;

    /**
     * Who pays for each of some households, read for them all at once.
     *
     * @param  list<Household>  $households  The households.
     * @return array<int, Person> By the households' row keys; a household whose payer is not on file is left out.
     */
    public function getPayersByHousehold(array $households): array;

    /**
     * Everyone in a household, the payer included, by name.
     *
     * @param  Household  $household  The household.
     * @return list<Person>
     */
    public function getPeople(Household $household): array;

    /**
     * Everyone who was in a household on a day, the first and the last day of a place included.
     *
     * @param  Household  $household  The household.
     * @param  string  $date  The day, `Y-m-d`.
     * @return list<Person>
     */
    public function getPeopleOnDate(Household $household, string $date): array;

    /**
     * The households a person was in on a day: one, or two on the day they moved, or none.
     *
     * @param  Person  $person  The person.
     * @param  string  $date  The day, `Y-m-d`.
     * @return list<Household>
     */
    public function getForPersonOnDate(Person $person, string $date): array;

    /**
     * The households each of some people was in on a day, in one read, by the people's row keys: each
     * person's households' row keys, none for a person in none.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $date  The day, `Y-m-d`.
     * @return array<int, list<int>>
     */
    public function getHouseholdKeysOnDate(array $personKeys, string $date): array;

    /**
     * The day each of some people first had a place in each household they had one in by a day, in one
     * read: the first day of their earliest place there, so a person who left and came back keeps the
     * day they first came.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @param  string  $date  The day, `Y-m-d`; a place that began after it is left out.
     * @return array<int, array<int, string>> Days, `Y-m-d`, by the people's row keys, then by the
     *                                        households'; none for a person with no place.
     */
    public function getMemberSinceDates(array $personKeys, string $date): array;

    /**
     * The households each of some people was in on each of some days, as {@see getHouseholdKeysOnDate()} answers
     * for one day, in one read for every day asked.
     *
     * @param  list<array{personKeys: list<int>, day: string}>  $asked  The people asked of on each day, `Y-m-d`.
     * @return list<array<int, list<int>>> In the order asked: each person's households' row keys, by the people's row keys, none for a person in none.
     */
    public function getHouseholdKeysOnDates(array $asked): array;

    /**
     * The day each of some people first had a place in each household by each of some days, as
     * {@see getMemberSinceDates()} answers for one day, in one read for every day asked.
     *
     * @param  list<array{personKeys: list<int>, day: string}>  $asked  The people asked of by each day, `Y-m-d`.
     * @return list<array<int, array<int, string>>> In the order asked: days, `Y-m-d`, by the people's row keys, then by the households'; none for a person with no place.
     */
    public function getMemberSinceDatesOnDates(array $asked): array;
}
