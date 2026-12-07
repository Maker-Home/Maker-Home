<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\NamedLock;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Jobs\BillingSwitch\SwitchReadyMemberships;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\BillingSwitch\AutomaticBillerSwitches;
use App\Services\BillingSwitch\BillerSwitches;
use App\Support\BillingSwitch\BillingSwitchSettings;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Settings\HeldByAnotherRunLock;

/**
 * The automatic switch (docs/design.md MIG-16, MIG-14, MIG-7, MIG-42, AUD-4), run as the scheduler runs
 * its hourly job, with the clock stopped: off, or outside production, it switches nothing; on, in
 * production, a ready membership is switched as the system, with the automatic reason; one not refreshed
 * lately is refreshed from the source and then switched; one not ready, one that needs a reason and one an
 * admin handed back are left, and the run goes on; the step itself asks the decider with no reason, so a
 * payer with no card is refused whatever words are recorded; a run that meets another's claim ends at
 * once; a source that cannot be reached ends the run and leaves the rest; and a second run switches
 * nothing again.
 */
final class AutomaticSwitchTest extends SourceRollWritesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->billingToday();
        $this->inEnvironment('production');
        $this->automatic(true);
    }

    public function test_off_it_switches_nothing(): void
    {
        $membership = $this->ready();
        $this->automatic(false);

        $this->runAutomatic();

        $this->assertSame(MembershipBiller::ImportSource, $this->reread($membership)->billed_by);
    }

    public function test_outside_production_it_switches_nothing(): void
    {
        $membership = $this->ready();
        $this->inEnvironment('local');

        $this->runAutomatic();

        $this->assertSame(MembershipBiller::ImportSource, $this->reread($membership)->billed_by);
    }

    public function test_a_ready_membership_is_switched_as_the_system_with_the_automatic_reason(): void
    {
        $membership = $this->ready();

        $this->runAutomatic();

        $stored = $this->reread($membership);
        $this->assertSame([MembershipBiller::Here, $this->today(), AutomaticBillerSwitches::REASON], [$stored->billed_by, $stored->biller_since, $stored->biller_reason]);
        $entry = DB::table('audit_entries')->where('record_public_id', $membership->public_id)->whereRaw('changes::text like ?', ['%"here"%'])->sole();
        $this->assertSame(['job', 'system', null, SwitchReadyMemberships::key()], [$entry->actor_origin, $entry->actor_type, $entry->actor_person_id, $entry->cause]);
        [, $as] = $this->signedIn(self::SWITCHES);
        $this->callOperation('GET', '/api/v1/billerSwitches?billedBy=here', null, $as)->assertStatus(200)
            ->assertJsonPath('items.0.switchedOn', $this->today())->assertJsonPath('items.0.billerReason', 'Switched automatically');
    }

    public function test_a_membership_not_refreshed_lately_is_refreshed_from_the_source_then_switched(): void
    {
        $payer = $this->payer();
        $membership = $this->atSource($payer, false);
        $this->assertSame(0, $this->refreshesOf($payer));

        $this->runAutomatic();

        $this->assertSame(1, $this->refreshesOf($payer), 'Refreshed once, at once.');
        $this->assertSame(MembershipBiller::Here, $this->reread($membership)->billed_by);
    }

    public function test_one_not_ready_one_that_needs_a_reason_and_one_handed_back_are_left_and_the_run_goes_on(): void
    {
        $renews = $this->fromSource($this->payer(), MembershipTermDays::monthBefore($this->today()), MembershipTermDays::after($this->today(), 10), true);
        $noCard = $this->atSource($this->payer(null), true);
        $handedBack = $this->ready();
        $this->switchAsAdmin($handedBack, MembershipBiller::Here)->assertStatus(200);
        $this->switchAsAdmin($handedBack, MembershipBiller::ImportSource, 'Charged twice; put right at the source.')->assertStatus(200);
        $ready = $this->ready();

        $this->runAutomatic();

        foreach ([$renews, $noCard, $handedBack] as $left) {
            $this->assertSame(MembershipBiller::ImportSource, $this->reread($left)->billed_by);
        }
        $this->assertSame(MembershipBiller::Here, $this->reread($ready)->billed_by);
    }

    public function test_a_source_that_cannot_be_reached_ends_the_run_and_leaves_the_rest(): void
    {
        $stale = $this->atSource($this->payer(), false);
        $ready = $this->ready();
        $this->app->make(HeldRecords::class)->refuse($this->source->name(), new Refusal(RefusalCode::Unavailable, 'The source cannot be reached.', 'A test of a source that cannot be reached.'));

        $this->runAutomatic();

        $this->assertSame(MembershipBiller::ImportSource, $this->reread($stale)->billed_by);
        $this->assertSame(MembershipBiller::ImportSource, $this->reread($ready)->billed_by, 'The run ends at the first refresh that fails, until the next hour.');
    }

    public function test_the_automatic_step_asks_the_decider_with_no_reason_so_a_payer_with_no_card_is_refused(): void
    {
        $noCard = $this->atSource($this->payer(null), true);

        $answer = $this->app->make(BillerSwitches::class)->setAutomatically($noCard, AutomaticBillerSwitches::REASON);

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::NoSavedMethod, $answer->code, 'The words recorded are not a reason given.');
        $stored = $this->reread($noCard);
        $this->assertSame([MembershipBiller::ImportSource, null], [$stored->billed_by, $stored->biller_reason]);
    }

    public function test_a_run_that_meets_the_claim_of_another_ends_at_once_and_switches_nothing(): void
    {
        $membership = $this->ready();
        $this->app->instance(NamedLock::class, new HeldByAnotherRunLock($this->app->make(NamedLock::class), AutomaticBillerSwitches::CLAIM));

        $this->runAutomatic();

        $this->assertSame(MembershipBiller::ImportSource, $this->reread($membership)->billed_by);
    }

    public function test_a_second_run_switches_nothing_again(): void
    {
        $membership = $this->ready();

        $this->runAutomatic();
        $this->runAutomatic();

        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $membership->public_id)->whereRaw('changes::text like ?', ['%"here"%'])->count());
    }

    public function test_the_job_is_scheduled_at_half_past_each_hour_and_may_be_scheduled_by_a_person(): void
    {
        $this->assertContains(SwitchReadyMemberships::class, $this->app->make(SchedulableJobs::class)->all());
        $this->assertInstanceOf(SchedulableJob::class, new SwitchReadyMemberships);
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === SwitchReadyMemberships::key()));
        $this->assertCount(1, $events);
        $this->assertSame('30 * * * *', $events[0]->expression, 'At half past, apart from the roll\'s write.');
    }

    /**
     * Turn the automatic switch on or off, as an admin does.
     *
     * @param  bool  $on  Whether it is on.
     */
    private function automatic(bool $on): void
    {
        $this->settings->set(BillingSwitchSettings::AUTOMATIC_SWITCH_ENABLED, $on);
    }

    /**
     * A membership the source bills that is ready to switch: refreshed just now, renewed by hand there,
     * and its payer holding a card here.
     */
    private function ready(): Membership
    {
        return $this->atSource($this->payer(), true);
    }

    /**
     * A membership the source bills, renewed by hand there, its holder linked to the source and held there
     * as the source's record says, so a refresh brings it again.
     *
     * @param  Person  $payer  Who holds and pays for it.
     * @param  bool  $refreshed  Whether the source brought it just now.
     */
    private function atSource(Person $payer, bool $refreshed): Membership
    {
        $paidThrough = MembershipTermDays::after($this->today(), 10);
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($this->today()), $paidThrough, refreshed: $refreshed);
        $this->linkPerson($payer, 'contact-'.$payer->public_id);
        $this->holdAtSource($payer, $membership, $paidThrough, true);
        $this->forgetPart();

        return $membership;
    }

    /**
     * Run the hourly job as the scheduler runs it, in the tick.
     */
    private function runAutomatic(): void
    {
        $this->app->forgetInstance(AutomaticBillerSwitches::class);
        $this->forgetPart();
        $this->app->call([new SwitchReadyMemberships, 'handle']);
    }

    /**
     * How many refreshes of a person the source has finished.
     *
     * @param  Person  $person  The person.
     */
    private function refreshesOf(Person $person): int
    {
        return DB::table('import_runs')->where('plugin_id', $this->sourceKey())->where('person_id', $person->id)->where('state', 'finished')->count();
    }
}
