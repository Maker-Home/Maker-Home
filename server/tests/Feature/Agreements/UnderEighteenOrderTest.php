<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Agreements\AgreementSigner;
use App\Models\Documents\Document;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\People\NewPerson;
use Illuminate\Support\Facades\DB;

/**
 * Whether a person is under 18 for an agreement's rule, read in its order (docs/design.md AGR-8, MEM-22):
 * the date of birth first; else the age the person stated; else the age band a plan added them as, a
 * child's band making them under 18; else they sign as an adult. Each case signs the person's own part
 * alone: a person under 18 still needs a parent's or guardian's, and anyone else is then current. The full
 * set, since it decides who is checked in.
 */
final class UnderEighteenOrderTest extends AgreementsTestCase
{
    public function test_the_date_of_birth_comes_first_then_the_stated_age_then_the_plans_band_then_an_adult(): void
    {
        $agreement = $this->agreement();
        $household = $this->planOf($this->people->person(40));
        $cases = [
            'under 18 by the date of birth, stated an adult' => [$this->stated($this->people->person(15), 'adult'), true],
            '18 or older by the date of birth, stated under 18' => [$this->stated($this->people->person(30), 'under18'), false],
            'no date of birth, stated under 18' => [$this->stated($this->noAge(), 'under18'), true],
            'no date of birth, stated an adult, added to a plan as a child' => [$this->onPlan($household, $this->stated($this->noAge(), 'adult'), 0), false],
            'no date of birth, added to a plan as a child' => [$this->onPlan($household, $this->noAge(), 16), true],
            'no date of birth, added to a plan as an adult' => [$this->onPlan($household, $this->noAge(), 18), false],
            'no age on record at all' => [$this->noAge(), false],
        ];

        foreach ($cases as $what => [$person, $under18]) {
            $this->sign($agreement, $person);
            $this->assertSame($under18 ? [false, [AgreementSigner::Guardian]] : [true, []], $this->partsOf($person, $agreement), $what);
        }
    }

    public function test_a_child_added_to_a_plan_is_current_only_once_a_parent_or_guardian_has_signed_too(): void
    {
        $agreement = $this->agreement();
        $payer = $this->people->person(40);
        $child = $this->onPlan($this->planOf($payer), $this->noAge(), 0);

        $this->assertSame([false, [AgreementSigner::Person, AgreementSigner::Guardian]], $this->partsOf($child, $agreement), 'No longer signing alone as an adult.');
        $this->sign($agreement, $child);
        $this->assertSame([false, [AgreementSigner::Guardian]], $this->partsOf($child, $agreement));
    }

    /**
     * A person with no date of birth.
     */
    private function noAge(): Person
    {
        return $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4))));
    }

    /**
     * A person with an age stated, saved on the record through its audited model, as no operation saves one
     * beside a date of birth.
     *
     * @param  Person  $person  The person.
     * @param  string  $statedAge  `adult` or `under18`.
     */
    private function stated(Person $person, string $statedAge): Person
    {
        DB::transaction(static function () use ($person, $statedAge): void {
            $person->setAttribute('stated_age', $statedAge);
            $person->save();
        });

        return $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
    }

    /**
     * A household of one paid for by a payer.
     *
     * @param  Person  $payer  Who pays.
     */
    private function planOf(Person $payer): Household
    {
        $household = $this->app->make(HouseholdRepository::class)->create($payer);
        $this->assertInstanceOf(Household::class, $household);

        return $household;
    }

    /**
     * A person added to a plan's household by its payer as an age band.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  The person.
     * @param  int  $ageBand  The age the band starts at.
     */
    private function onPlan(Household $household, Person $person, int $ageBand): Person
    {
        $payer = $this->stored(Person::class)->whereKey($household->payer_person_id)->firstOrFail();
        $this->assertTrue($this->app->make(HouseholdRepository::class)->addToPlan($household, $person, $ageBand, ActedBy::person($payer)));

        return $person;
    }

    /**
     * Whether a person is current in an agreement now and who still signs it for them, as their states give it.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @return array{0: bool, 1: list<AgreementSigner>}
     */
    private function partsOf(Person $person, Document $agreement): array
    {
        $state = $this->signatures->statesOf($person, [$agreement], $this->now())[0];
        $this->assertSame($state->current, $this->signatures->isCurrent($person, $agreement, $this->now()));
        $this->assertSame($state->stillToSign, $this->signatures->stillToSignOfEach([[$person, $agreement]], $this->now())[0], 'The batched read agrees.');

        return [$state->current, $state->stillToSign];
    }

    /**
     * The moment now, by the clock the system is given.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
