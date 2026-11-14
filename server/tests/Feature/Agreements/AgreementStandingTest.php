<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Memberships\StandingCondition;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\Standing;
use App\Models\Agreements\Agreement;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipService;
use App\Support\Agreements\AgreementChange;
use App\Support\Memberships\CoverStart;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\StandingConditions;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * Agreements hold a membership at pending until they are signed (docs/design.md MEM-6, MIG-24, AGR-8,
 * the plan's decision 44): only for a cover that began on or after the day agreements took effect here,
 * only until each agreement required on the day it began is signed once, and as of the day asked. Nothing
 * later returns a member to pending, and a membership's own standing, which billing reads, is never held.
 * The condition is asked once for a page.
 */
final class AgreementStandingTest extends AgreementsTestCase
{
    private MembershipStandings $standings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->standings = $this->app->make(MembershipStandings::class);
    }

    public function test_a_person_held_to_an_agreement_is_pending_until_they_have_signed_and_nothing_later_returns_them_to_pending(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->onlyHolding($this->agreement());
        $person = $this->people->person();
        $membership = $this->paidFrom($person, 0, 30);

        $this->assertSame(Standing::Pending, $this->standings->personNow($person)->standing);
        $this->assertSame(Standing::Pending, $this->standings->peopleNow([$person])[$person->id]);
        $this->assertSame(Standing::Pending, $this->standings->membershipAt($membership, $this->now()));
        $this->assertSame(Standing::Good, $this->standings->ownStandingsAt([$membership], $this->now())[$membership->id], 'A membership\'s own standing, which billing reads, is never held.');

        $this->sign($agreement, $person);
        $this->assertSame(Standing::Good, $this->standings->personNow($person)->standing);
        $this->assertSame(Standing::Good, $this->standings->membershipAt($membership, $this->now()));

        $this->travelTo(CarbonImmutable::now()->addDays(2));
        $this->book->publish($agreement, 'The second text.');
        $this->agreement();
        $this->assertSame(Standing::Good, $this->standings->personNow($person)->standing, 'A new version and a new agreement hold nobody whose cover began before them.');
    }

    public function test_one_whose_cover_began_before_the_setting_or_before_the_agreement_is_not_held(): void
    {
        $this->holdFrom($this->fixture->day(1));
        $this->onlyHolding($this->agreement());
        $beforeTheSetting = $this->people->person();
        $this->paidFrom($beforeTheSetting, 0, 30);
        $this->assertSame(Standing::Good, $this->standings->personNow($beforeTheSetting)->standing);

        $this->holdFrom($this->fixture->day(-30));
        $beforeTheAgreement = $this->people->person();
        $this->paidFrom($beforeTheAgreement, -10, 30);
        $this->assertSame(Standing::Good, $this->standings->personNow($beforeTheAgreement)->standing);

        $this->holdFrom('');
        $nobodyHeld = $this->people->person();
        $this->paidFrom($nobodyHeld, 0, 30);
        $this->assertSame(Standing::Good, $this->standings->personNow($nobodyHeld)->standing, 'With the setting empty, nobody is held.');
    }

    public function test_standing_for_a_day_before_a_signature_reads_pending(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->onlyHolding($this->agreement());
        $person = $this->people->person();
        $this->paidFrom($person, 0, 60);
        $dayOne = $this->fixture->day(1);

        $this->travelTo(CarbonImmutable::now()->addDays(3));
        $this->sign($agreement, $person);

        $this->assertSame(Standing::Pending, $this->standings->personOn($person, $dayOne)->standing);
        $this->assertSame(Standing::Good, $this->standings->personNow($person)->standing);
    }

    public function test_a_member_who_turns_18_is_not_current_and_still_in_good_standing(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $agreement = $this->onlyHolding($this->agreement());
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $this->paidFrom($minor, 0, 400);
        $this->assertSame(Standing::Pending, $this->standings->personNow($minor)->standing);
        $this->sign($agreement, $minor, $guardian);
        $this->assertSame(Standing::Good, $this->standings->personNow($minor)->standing);

        $this->travelTo(CarbonImmutable::now()->addYearNoOverflow()->addDay());

        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()));
        $this->assertSame(Standing::Good, $this->standings->personNow($minor)->standing);
    }

    public function test_a_list_of_fifty_memberships_asks_the_condition_once(): void
    {
        $this->holdFrom($this->fixture->day(0));
        $this->onlyHolding($this->agreement());
        $counting = new class implements StandingCondition
        {
            /** @var list<int> How many covers each call was asked about, in order. */
            public array $calls = [];

            /**
             * Count the call and hold nobody.
             *
             * @param  list<CoverStart>  $covers  The covers.
             * @param  \DateTimeImmutable  $at  The moment.
             * @return list<CoverStart>
             */
            #[\Override]
            public function heldPending(array $covers, \DateTimeImmutable $at): array
            {
                $this->calls[] = count($covers);

                return [];
            }
        };
        $this->app->make(StandingConditions::class)->add(static fn (): StandingCondition => $counting);
        $people = [];
        $memberships = [];
        for ($n = 0; $n < 50; $n++) {
            $people[] = $person = $this->people->person();
            $memberships[] = $this->paidFrom($person, 0, 30);
        }

        $views = $this->app->make(MembershipService::class)->views($memberships);
        $this->assertSame([50], $counting->calls);
        $this->assertSame(['pending'], array_values(array_unique(array_map(static fn (MembershipView $view): string => $view->standing->value, $views))));

        $standings = $this->standings->peopleNow($people);
        $this->assertSame([50, 50], $counting->calls);
        $this->assertSame(['pending'], array_values(array_unique(array_map(static fn (?Standing $standing): ?string => $standing?->value, array_values($standings)))));
    }

    /**
     * Make one agreement the only one that holds memberships, as other tests of the run leave theirs.
     *
     * @param  Agreement  $agreement  The agreement.
     */
    private function onlyHolding(Agreement $agreement): Agreement
    {
        foreach ($this->stored(Agreement::class)->whereNotNull('holds_memberships_from')->whereKeyNot($agreement->id)->get() as $other) {
            $this->book->change($other, new AgreementChange(holdsMemberships: false));
        }

        return $agreement;
    }

    /**
     * A membership of one person paid over days counted from today.
     *
     * @param  Person  $person  The holder.
     * @param  int  $from  The first day.
     * @param  int  $through  The last paid day.
     */
    private function paidFrom(Person $person, int $from, int $through): Membership
    {
        $memberships = $this->app->make(Memberships::class);
        $membership = $memberships->open(new NewMembership($person, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
