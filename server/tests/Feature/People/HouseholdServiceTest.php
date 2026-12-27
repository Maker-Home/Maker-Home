<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonAges;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Memberships\PlanFields;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * A household is people paid for together by one payer who is one of them, a person is in at most one at a time, and
 * each place is kept with its first and last day (MEM-2, MEM-17).
 */
final class HouseholdServiceTest extends PeopleTestCase
{
    private HouseholdRepository $households;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->households = $this->app->make(HouseholdRepository::class);
    }

    public function test_a_household_holds_its_payer_and_its_people(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->household();

        $this->assertSame($payer->id, $this->households->getPayer($household)->id);
        $this->assertEqualsCanonicalizing([$payer->id, $adult->id, $minor->id], $this->ids($this->households->getPeople($household)));
        $this->assertSame($household->id, $this->households->findForPerson($minor)?->id);
        $this->assertSame($household->id, $this->households->find($household->public_id)?->id);
        $this->assertNull($this->households->find('nope'));
    }

    public function test_a_person_past_the_most_a_plan_covers_is_not_added(): void
    {
        $household = $this->households->create($this->fixture->person());
        $this->assertInstanceOf(Household::class, $household);
        for ($made = 1; $made < PlanFields::MOST_PEOPLE_COVERED; $made++) {
            $this->assertTrue($this->households->add($household, $this->fixture->person()));
        }

        $refused = $this->households->add($household, $this->fixture->person());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('A household can have at most 50 people. Take someone out before you add another.', $refused->message);
        $this->assertCount(PlanFields::MOST_PEOPLE_COVERED, $this->households->getPeople($household));
    }

    public function test_a_person_is_in_one_household_only(): void
    {
        ['household' => $household, 'adult' => $adult] = $this->fixture->household();
        $other = $this->households->create($this->fixture->person());
        $this->assertInstanceOf(Household::class, $other);

        $this->assertRefused(RefusalCode::HouseholdConflict, $this->households->add($other, $adult));
        $this->assertRefused(RefusalCode::HouseholdConflict, $this->households->create($adult));
        $this->assertTrue($this->households->add($household, $adult));
        $this->assertSame($household->id, $this->households->findForPerson($adult)?->id);
    }

    public function test_the_payer_is_replaced_before_leaving(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->fixture->household();
        $stranger = $this->fixture->person();

        $this->assertRefused(RefusalCode::StillDependedOn, $this->households->remove($household, $payer));
        $this->assertRefused(RefusalCode::UnknownReference, $this->households->changePayer($household, $stranger));
        $this->assertRefused(RefusalCode::UnknownReference, $this->households->remove($household, $stranger));
        $this->assertTrue($this->households->changePayer($household, $adult));
        $this->assertTrue($this->households->remove($household, $payer));

        $this->assertNull($this->households->findForPerson($payer));
        $this->assertSame($adult->id, $this->households->getPayer($household)->id);
    }

    public function test_each_change_decides_from_the_stored_payer_not_the_model_it_was_handed(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->fixture->household();
        $loadedBefore = $this->stored(Household::class)->whereKey($household->id)->firstOrFail();
        $this->assertTrue($this->households->changePayer($household, $adult));

        $this->assertRefused(RefusalCode::StillDependedOn, $this->households->remove($loadedBefore, $adult));
        $this->assertTrue($this->households->remove($loadedBefore, $payer));

        $stored = $this->stored(Household::class)->whereKey($household->id)->firstOrFail();
        $this->assertSame($adult->id, $stored->payer_person_id);
        $this->assertSame($household->id, $this->households->findForPerson($adult)?->id);
        $this->assertSame($adult->id, $household->payer_person_id);
    }

    public function test_each_place_is_kept_with_its_first_and_last_day_and_who_was_in_a_household_on_a_day_is_answered(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->household();
        $start = CarbonImmutable::now();
        $firstDay = $this->today();
        $this->travelTo($start->addDays(5));
        $this->assertTrue($this->households->remove($household, $adult));
        $leftOn = $this->today();
        $this->travelTo($start->addDays(9));
        $other = $this->households->create($adult);
        $this->assertInstanceOf(Household::class, $other);
        $movedOn = $this->today();

        $this->assertEqualsCanonicalizing([$payer->id, $adult->id, $minor->id], $this->ids($this->households->getPeopleOnDate($household, $firstDay)));
        $this->assertEqualsCanonicalizing([$payer->id, $adult->id, $minor->id], $this->ids($this->households->getPeopleOnDate($household, $leftOn)), 'The last day of a place is a day in it.');
        $this->assertEqualsCanonicalizing([$payer->id, $minor->id], $this->ids($this->households->getPeopleOnDate($household, $movedOn)));
        $this->assertEqualsCanonicalizing([$payer->id, $minor->id], $this->ids($this->households->getPeople($household)));
        $this->assertSame([], $this->households->getPeopleOnDate($household, $start->subDay()->format('Y-m-d')), 'Nobody was in it before it was made.');
        $this->assertSame([$household->id], array_map(static fn (Household $one): int => $one->id, $this->households->getForPersonOnDate($adult, $leftOn)));
        $this->assertSame([], $this->households->getForPersonOnDate($adult, $start->addDays(7)->format('Y-m-d')));
        $this->assertSame([$other->id], array_map(static fn (Household $one): int => $one->id, $this->households->getForPersonOnDate($adult, $movedOn)));
        $this->assertSame($other->id, $this->households->findForPerson($adult)?->id);
        $places = $this->stored(HouseholdMember::class)->where('person_id', $adult->id)->orderBy('id')->get();
        $this->assertSame([[$firstDay, $leftOn], [$movedOn, null]], $places->map(static fn (HouseholdMember $place): array => [$place->first_day, $place->last_day])->all());
    }

    public function test_one_who_leaves_and_comes_back_the_same_day_holds_one_place_now(): void
    {
        ['household' => $household, 'adult' => $adult] = $this->fixture->household();

        $this->assertTrue($this->households->remove($household, $adult));
        $this->assertTrue($this->households->add($household, $adult));

        $this->assertSame(1, $this->stored(HouseholdMember::class)->where('person_id', $adult->id)->whereNull('last_day')->count());
        $this->assertSame([$household->id], array_map(static fn (Household $one): int => $one->id, $this->households->getForPersonOnDate($adult, $this->today())));
    }

    /**
     * Today, in the organization's days.
     */
    private function today(): string
    {
        return $this->app->make(PersonAges::class)->today()->format('Y-m-d');
    }

    /**
     * The row keys of some people.
     *
     * @param  list<Person>  $people  The people.
     * @return list<int>
     */
    private function ids(array $people): array
    {
        return array_map(static fn (Person $person): int => $person->id, $people);
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  RefusalCode  $code  The code expected.
     * @param  true|Household|Refusal  $result  The answer.
     */
    private function assertRefused(RefusalCode $code, true|Household|Refusal $result): void
    {
        $this->assertInstanceOf(Refusal::class, $result);
        $this->assertSame($code, $result->code);
    }
}
