<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Memberships\MembershipBiller;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Imports\ImportRuns;
use App\Support\Billing\BillingDay;
use Carbon\CarbonImmutable;
use Tests\Feature\Billing\MembershipTermDays;

/**
 * Handing a membership billed here back to the import source (docs/design.md MIG-14, MIG-16), with the
 * clock stopped: it needs a reason, its link to the source, nothing invoiced here unpaid, a refresh in the
 * last 15 minutes and the source's last paid day on or after the last day paid here, each refused with
 * its words and nothing changed; once handed back, the schedule bills it no more.
 */
final class HandBackTest extends BillingSwitchTestCase
{
    private const string REASON = 'The member asked to stay with the old system for now.';

    public function test_a_hand_back_is_refused_without_a_reason(): void
    {
        [, $membership] = $this->switchedAndPaid();

        $this->switchAsAdmin($membership, MembershipBiller::ImportSource)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.reason', 'You can\'t hand this membership back without a reason.');
        $this->assertSame(MembershipBiller::Here, $this->reread($membership)->billed_by);
    }

    public function test_a_hand_back_is_refused_for_a_membership_with_no_link_to_the_source(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));

        $this->switchAsAdmin($membership, MembershipBiller::ImportSource, self::REASON)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.membership', 'You can\'t hand this membership back until it is linked to its record at the source.');
        $this->assertSame(MembershipBiller::Here, $this->reread($membership)->billed_by);
    }

    public function test_a_hand_back_is_refused_while_its_invoice_here_is_unpaid(): void
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->bill($payer, $today);

        $this->switchAsAdmin($membership, MembershipBiller::ImportSource, self::REASON)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.membership', 'You can\'t hand this membership back while its invoice here is unpaid.');
        $this->assertSame(MembershipBiller::Here, $this->reread($membership)->billed_by);
    }

    public function test_a_hand_back_is_refused_until_it_is_refreshed_and_until_the_source_s_day_covers_the_days_paid_here(): void
    {
        [$payer, $membership, $paidHere] = $this->switchedAndPaid();
        $this->travel(16)->minutes();

        $this->switchAsAdmin($membership, MembershipBiller::ImportSource, self::REASON)->assertStatus(409)->assertJsonPath('error.code', 'sourceRecordStale')
            ->assertJsonPath('error.message', 'You can\'t hand this membership back until it has been refreshed from the source in the last 15 minutes.');
        $this->refresh($payer);
        $words = CarbonImmutable::parse($paidHere)->format('l, F j, Y');
        $this->switchAsAdmin($membership, MembershipBiller::ImportSource, self::REASON)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.membership', "You can't hand this membership back until the source's renewal day is on or after {$words}, the last day paid here. Change it there, then refresh it.");
        $this->assertSame(MembershipBiller::Here, $this->reread($membership)->billed_by);

        $this->sourceNowSays($membership, $paidHere, true);
        $this->refresh($payer);
        $this->switchAsAdmin($membership, MembershipBiller::ImportSource, self::REASON)->assertStatus(200)->assertJsonPath('billedBy', 'importSource')
            ->assertJsonPath('billerReason', self::REASON)->assertJsonPath('switchedOn', null);
    }

    public function test_a_hand_back_is_refused_while_a_run_of_the_source_is_under_way(): void
    {
        [$payer, $membership, $paidHere] = $this->switchedAndPaid();
        $this->sourceNowSays($membership, $paidHere, true);
        $this->refresh($payer);
        $this->asImport(fn (): mixed => $this->app->make(ImportRuns::class)->start($this->source, false, null, null));

        $this->switchAsAdmin($membership, MembershipBiller::ImportSource, self::REASON)->assertStatus(409)->assertJsonPath('error.code', 'runInProgress')
            ->assertJsonPath('error.message', 'You can\'t hand this membership back while an import from the source is running. Try again when it is done.');
        $this->assertSame(MembershipBiller::Here, $this->reread($membership)->billed_by);
    }

    public function test_a_membership_handed_back_is_never_billed_again_by_the_schedule(): void
    {
        [$payer, $membership, $paidHere] = $this->switchedAndPaid();
        $this->sourceNowSays($membership, $paidHere, true);
        $this->refresh($payer);
        $this->switchAsAdmin($membership, MembershipBiller::ImportSource, self::REASON)->assertStatus(200);
        $renewals = count($this->renewals($payer));

        foreach ([1, 2, 10] as $days) {
            $this->onDay(MembershipTermDays::after($paidHere, $days));
            $this->runSchedule();
        }

        $this->assertCount($renewals, $this->renewals($payer), 'The source bills it again; nothing more is raised here.');
        $this->assertSame([MembershipBiller::ImportSource, self::REASON], [$this->reread($membership)->billed_by, $this->reread($membership)->biller_reason]);
    }

    /**
     * A membership the source billed, switched here today and its first term here paid by its card.
     *
     * @return array{0: Person, 1: Membership, 2: string} The payer, the membership and its last day paid here.
     */
    private function switchedAndPaid(): array
    {
        $today = $this->billingToday();
        $payer = $this->payer();
        $membership = $this->fromSource($payer, MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, -1));
        $this->switchAsAdmin($membership, MembershipBiller::Here)->assertStatus(200);
        $this->runSchedule();
        $paidHere = MembershipTermDays::lastOf(new BillingDay($today), $today);
        $this->assertSame($paidHere, $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$this->reread($membership)])[$membership->id]->paidThrough(), 'Its first term here is paid.');

        return [$payer, $membership, $paidHere];
    }
}
