<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use App\Support\System\SystemSettings;

/**
 * Plans and memberships for tests and for sample data, built through the memberships part's services as
 * an operation would build them, never by writing rows.
 *
 * Every plan's name carries a random tail, so what one test makes never meets what another made. Days
 * are counted from today as the memberships part counts it, in the organization's zone, so a member made
 * in grace is in grace whatever the day. A paid span here stands for a payment taken here. The caller
 * sets who is acting.
 */
final readonly class MembershipFixture
{
    /** The grace period of a sample plan, in days. */
    public const int GRACE_DAYS = 14;

    /**
     * @param  PlanService  $plans  Makes plans.
     * @param  MembershipRepository  $memberships  Opens memberships and records their spans.
     * @param  PersonFixture  $people  Makes the people who hold them.
     * @param  MembershipDays  $days  Today.
     * @param  RandomSource  $random  The tail of every name.
     * @param  SettingsReader  $settings  The organization's currency, which a plan is priced in.
     */
    public function __construct(
        private PlanService $plans,
        private MembershipRepository $memberships,
        private PersonFixture $people,
        private MembershipDays $days,
        private RandomSource $random,
        private SettingsReader $settings,
    ) {}

    /**
     * A plan for one person, monthly, with a grace period of {@see GRACE_DAYS} days.
     *
     * @param  int  $graceDays  Its grace period in days.
     */
    public function plan(int $peopleCovered = 1, int $graceDays = self::GRACE_DAYS): Plan
    {
        return $this->accepted($this->plans->create(new NewPlan(
            name: 'Sample Plan '.bin2hex($this->random->bytes(4)),
            price: new Money(2500 * $peopleCovered, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)),
            term: PlanTerm::Monthly,
            peopleCovered: $peopleCovered,
            gracePeriodSeconds: $graceDays * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        )));
    }

    /**
     * A membership paid from some days ago to some days on, so in good standing today.
     *
     * @param  ?Plan  $plan  The plan; a new one when null.
     * @param  ?Person  $holder  Who holds it; a new adult when null.
     */
    public function inGoodStanding(?Plan $plan = null, ?Person $holder = null): Membership
    {
        return $this->paid($plan ?? $this->plan(), $holder ?? $this->people->person(), -10, 20);
    }

    /**
     * A membership whose last paid day was three days ago, inside the grace period.
     *
     * @param  ?Plan  $plan  The plan; a new one when null.
     */
    public function inGrace(?Plan $plan = null): Membership
    {
        return $this->paid($plan ?? $this->plan(), $this->people->person(), -33, -3);
    }

    /**
     * A membership whose paid first term waits for a program (MEM-24): its payment recorded its span
     * from some days ago with no last day, so it stands pending until the term starts.
     *
     * @param  ?Plan  $plan  The plan; a new one when null.
     * @param  ?Person  $holder  Who holds it; a new adult when null.
     */
    public function firstTermWaiting(?Plan $plan = null, ?Person $holder = null): Membership
    {
        $membership = $this->accepted($this->memberships->create(new NewMembership($holder ?? $this->people->person(), $plan ?? $this->plan())));
        $this->accepted($this->memberships->recordPeriod($membership, $this->day(-5), null, MembershipWriter::Payment));

        return $membership;
    }

    /**
     * A membership whose last paid day was well before the grace period.
     *
     * @param  ?Plan  $plan  The plan; a new one when null.
     */
    public function lapsed(?Plan $plan = null): Membership
    {
        return $this->paid($plan ?? $this->plan(), $this->people->person(), -60, -30);
    }

    /**
     * A paid family membership covering a household of three: its payer holds it.
     *
     * @return array{membership: Membership, household: Household, payer: Person, adult: Person, minor: Person}
     */
    public function family(): array
    {
        $household = $this->people->household();
        $plan = $this->plan(4);
        $membership = $this->accepted($this->memberships->create(new NewMembership($household['payer'], $plan, household: $household['household'])));
        $this->accepted($this->memberships->recordPeriod($membership, $this->day(-10), $this->day(20), MembershipWriter::Payment));

        return ['membership' => $membership, ...$household];
    }

    /**
     * A sponsored membership, which an admin assigned without charge, with no end.
     */
    public function assigned(Person $by): Membership
    {
        return $this->accepted($this->memberships->assign($this->people->person(), $this->plan(), 'Sample assignment.', null, ActedBy::person($by)));
    }

    /**
     * The memberships loaded as sample data: one of each shape above.
     *
     * @return list<Membership>
     */
    public function samples(): array
    {
        $plan = $this->plan();

        return [
            $this->inGoodStanding($plan),
            $this->inGrace($plan),
            $this->lapsed($plan),
            $this->family()['membership'],
            $this->assigned($this->people->person()),
        ];
    }

    /**
     * A day some days from today, `Y-m-d`; a negative count goes back.
     *
     * @param  int  $days  How many days on.
     */
    public function day(int $days): string
    {
        return MembershipDetails::addDays($this->days->today(), $days);
    }

    /**
     * A membership of one person with one paid span, from and to days counted from today.
     *
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     */
    private function paid(Plan $plan, Person $holder, int $from, int $through): Membership
    {
        $membership = $this->accepted($this->memberships->create(new NewMembership($holder, $plan)));
        $this->accepted($this->memberships->recordPeriod($membership, $this->day($from), $this->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * Stop at a refusal a fixture should never meet.
     *
     * @template TAnswer of object
     *
     * @param  TAnswer|Refusal  $result  What a service answered.
     * @return TAnswer
     *
     * @throws \LogicException When it refused.
     */
    private function accepted(object $result): object
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("A sample was refused: {$result->devMessage}");
        }

        return $result;
    }
}
