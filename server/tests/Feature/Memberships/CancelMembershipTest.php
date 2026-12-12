<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Billing\VoidEndedTerms;
use App\Jobs\Memberships\SendMembershipNotice;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\EndedTerms;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipNotices;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;

/**
 * cancelMembership and reactivateMembership (docs/design.md MEM-9, PAY-28, SEC-59, D269): the payer cancels at
 * once and is asked no reauthentication, an admin acting for them a recent one; the membership runs to the
 * later of its last paid day and today, which the read gives as `endsOn`, and then ends. No money moves and
 * nothing more is charged, so the schedule raises no renewal and a renewal's charge not yet sent is dropped. The
 * cancellation is announced, and every adult on the plan is told, each time once. Until the last day has passed
 * it is taken back, and the membership renews again once.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class CancelMembershipTest extends BillingTestCase
{
    /** What an admin who cancels for a member holds, with the classes that read the answer whole. */
    private const array ADMIN = [Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView];

    /** The tables of the ledger, which canceling never writes. */
    private const array LEDGER_TABLES = ['invoices', 'invoice_lines', 'invoice_adjustments', 'payments', 'payment_allocations', 'credits', 'refunds', 'refund_lines'];

    public function test_the_payer_cancels_with_no_reauthentication_it_runs_to_its_last_paid_day_and_a_repeat_changes_nothing(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($membership);
        [, $as] = $this->signedIn(person: $holder);
        $ledger = $this->ledgerRows();

        $response = $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $as);

        $response->assertStatus(200)->assertJsonPath('standing', 'good')->assertJsonPath('endsOn', $this->fixture->day(20))->assertJsonPath('paidThrough', $this->fixture->day(20));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertNotNull($response->json('canceledAt'));
        $this->assertSame([], $this->reauthentications->asked, 'The payer is asked no reauthentication.');
        $stored = $this->membership($membership);
        $this->assertSame($holder->id, $stored->canceled_by_person_id);
        $entry = DB::table('audit_entries')->where('record_type', 'membership')->where('record_public_id', $membership->public_id)->where('action', 'updated')->sole();
        $this->assertSame([$holder->public_id, 'cancelMembership'], [$entry->actor_person_id, $entry->operation_id]);
        $this->assertSame([['membershipId' => $membership->public_id, 'personId' => $holder->public_id, 'endsOn' => $this->fixture->day(20)]], $this->announced(HookName::MembershipCanceled, $membership->public_id));
        $this->assertSame([MembershipNotices::CANCELED], $this->membershipNoticesQueued($membership));
        $this->assertSame($ledger, $this->ledgerRows(), 'Canceling moves no money.');

        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $as)->assertStatus(200)->assertJsonPath('canceledAt', $response->json('canceledAt'));
        $this->assertCount(1, $this->announced(HookName::MembershipCanceled, $membership->public_id), 'A repeat announces nothing.');
        $this->assertSame([MembershipNotices::CANCELED], $this->membershipNoticesQueued($membership), 'A repeat tells nobody again.');

        $this->travel(21)->days();
        [, $later] = $this->signedIn(person: $holder);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $later)->assertStatus(200)->assertJsonPath('standing', 'ended')->assertJsonPath('endsOn', $this->fixture->day(-1));
    }

    public function test_the_payer_takes_it_back_the_cancellation_is_cleared_everyone_is_told_and_no_hook_is_announced(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->holderOf($membership);
        [, $as] = $this->signedIn(person: $holder);
        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $as)->assertStatus(200);

        $kept = $this->callOperationFromRead('POST', $this->reactivatePath($membership), null, $as);

        $kept->assertStatus(200)->assertJsonPath('canceledAt', null)->assertJsonPath('endsOn', null)->assertJsonPath('standing', 'good');
        $this->assertSame('no-store', $kept->headers->get('Cache-Control'));
        $this->assertNull($this->membership($membership)->canceled_by_person_id);
        $this->assertCount(1, $this->announced(HookName::MembershipCanceled, $membership->public_id), 'Keeping it announces no hook.');
        $this->assertSame([MembershipNotices::CANCELED, MembershipNotices::REACTIVATED], $this->membershipNoticesQueued($membership));
        $this->callOperationFromRead('POST', $this->reactivatePath($membership), null, $as)->assertStatus(200)->assertJsonPath('canceledAt', null);
        $this->assertCount(2, $this->membershipNoticesQueued($membership), 'One not canceled is answered as it stands, and nobody is told again.');

        $this->sendNotices($membership);
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['target']->recipient->person?->id === $holder->id));
        $this->assertSame([MembershipNotices::REACTIVATED], array_column($told, 'key'), 'A cancellation taken back before its notice went tells nothing of it.');
    }

    public function test_an_admin_cancels_for_the_payer_only_with_a_recent_reauthentication_and_is_recorded_as_who_canceled(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->fixture->inGoodStanding();

        $this->reauthentications->given = false;
        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperationFromRead('POST', $this->reactivatePath($membership), null, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertNull($this->membership($membership)->canceled_at);
        $this->assertSame([], $this->membershipNoticesQueued($membership));

        $this->reauthentications->given = true;
        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $as)->assertStatus(200)->assertJsonPath('endsOn', $this->fixture->day(20));

        $this->assertSame($admin->id, $this->membership($membership)->canceled_by_person_id);
        $this->assertContains(['recent', 'cancelMembership'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));
        $this->callOperationFromRead('POST', $this->reactivatePath($membership), null, $as)->assertStatus(200)->assertJsonPath('canceledAt', null);
    }

    public function test_canceled_in_grace_it_ends_the_next_day_and_can_no_longer_be_kept_or_canceled(): void
    {
        $membership = $this->fixture->inGrace();
        $holder = $this->holderOf($membership);
        [, $as] = $this->signedIn(person: $holder);

        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $as)->assertStatus(200)->assertJsonPath('standing', 'grace')->assertJsonPath('endsOn', $this->fixture->day(0));

        $this->travel(1)->days();
        [, $later] = $this->signedIn(person: $holder);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $later)->assertStatus(200)->assertJsonPath('standing', 'ended');
        $this->callOperationFromRead('POST', $this->reactivatePath($membership), null, $later)->assertStatus(409)->assertJsonPath('error.code', 'membershipEnded')
            ->assertJsonPath('error.message', 'This membership has ended, so it can no longer be kept. To come back, join again.');
        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $later)->assertStatus(409)->assertJsonPath('error.code', 'membershipEnded');
        $this->assertNotNull($this->membership($membership)->canceled_at, 'An ended membership stays as it was.');
    }

    public function test_an_assigned_membership_is_not_renewing_and_one_the_import_source_bills_is_in_charge_elsewhere(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $assigned = $this->fixture->assigned($admin);
        $imported = $this->actors->actingAs(self::importActor(), function (): Membership {
            $opened = $this->app->make(MembershipRepository::class)->create(new NewMembership($this->people->person(), $this->fixture->plan(), billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $opened);

            return $opened;
        });

        $this->callOperationFromRead('POST', $this->cancelPath($assigned), null, $as)->assertStatus(409)->assertJsonPath('error.code', 'notRenewing');
        $this->callOperationFromRead('POST', $this->cancelPath($imported), null, $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $this->callOperationFromRead('POST', $this->reactivatePath($imported), null, $as)->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');

        $this->assertNull($this->membership($assigned)->canceled_at);
        $this->assertNull($this->membership($imported)->canceled_at);
    }

    public function test_another_person_s_membership_and_another_adult_on_the_plan_are_refused_and_nothing_else_gets_through(): void
    {
        $family = $this->fixture->family();
        $membership = $family['membership'];
        [, $asAdult] = $this->signedIn(person: $family['adult']);
        [, $asStranger] = $this->signedIn();
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        $unknown = '/api/v1/memberships/'.$this->unknownId()->value.'/cancel';

        $nobody = $this->callOperationFromRead('POST', $unknown, null, $asStranger)->assertStatus(403);
        $this->assertSame($nobody->getContent(), $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $asStranger)->assertStatus(403)->getContent(), 'Another person\'s membership is refused as one that does not exist is.');
        $this->assertSame($nobody->getContent(), $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $asAdult)->assertStatus(403)->getContent(), 'Another adult on the plan does not cancel it (PRM-15).');
        $this->callOperationFromRead('POST', $this->reactivatePath($membership), null, $asAdult)->assertStatus(403);
        $this->callOperationFromRead('POST', $this->cancelPath($membership), ['reason' => 'Moving away.'], $asPayer)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperationFromRead('POST', $this->reactivatePath($membership), ['refund' => true], $asPayer)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['refund']]]);
        $this->assertNull($this->membership($membership)->canceled_at);

        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $asPayer)->assertStatus(200);
        $this->assertSame($family['payer']->id, $this->membership($membership)->canceled_by_person_id);
    }

    public function test_every_adult_on_the_plan_is_told_under_one_cause_and_the_child_is_not(): void
    {
        $family = $this->fixture->family();
        $membership = $family['membership'];
        [, $as] = $this->signedIn(person: $family['payer']);
        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $as)->assertStatus(200);

        $this->sendNotices($membership);

        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === MembershipNotices::CANCELED && str_contains($sent['origin'], $membership->public_id)));
        $people = array_map(static fn (array $sent): ?int => $sent['target']->recipient->person?->id, $told);
        sort($people);
        $expected = [$family['payer']->id, $family['adult']->id];
        sort($expected);
        $this->assertSame($expected, $people, 'The payer and the other adult are told, and the child is not.');
        $this->assertSame($this->fixture->day(20), $told[0]['target']->parameters['endsOn']);
        $this->assertSame(1, count(array_unique(array_column($told, 'origin'))), 'One cancellation is one cause.');
    }

    #[Group('slow')]
    public function test_canceled_nothing_is_raised_on_the_due_day_or_the_next_and_kept_again_it_renews_once(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $canceled = $this->payer();
        $kept = $this->payer();
        $one = $this->paidMembership($canceled, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $other = $this->paidMembership($kept, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        [, $asCanceled] = $this->signedIn(person: $canceled);
        [, $asKept] = $this->signedIn(person: $kept);
        $this->callOperationFromRead('POST', $this->cancelPath($one), null, $asCanceled)->assertStatus(200)->assertJsonPath('endsOn', MembershipTermDays::lastOf($billingDay, $today));
        $this->callOperationFromRead('POST', $this->cancelPath($other), null, $asKept)->assertStatus(200);
        $this->callOperationFromRead('POST', $this->reactivatePath($other), null, $asKept)->assertStatus(200);
        $ledger = $this->ledgerRows();

        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $this->runHour();
        $this->runHour();
        $this->onDay(MembershipTermDays::after($due, 1));
        $this->runHour();

        $this->assertSame([], $this->renewals($canceled), 'The schedule raises nothing for a canceled membership.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $canceled->id)->count());
        $this->assertCount(1, $this->renewals($kept), 'Kept again first, it renews once.');
        $this->assertGreaterThan($ledger['invoices'], DB::table('invoices')->count());
    }

    public function test_a_renewal_s_charge_not_yet_sent_is_dropped_and_one_paid_before_the_cancel_keeps_its_term(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $unsent = $this->payer();
        $paid = $this->payer();
        $first = $this->paidMembership($unsent, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $second = $this->paidMembership($paid, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $this->assertNotInstanceOf(Refusal::class, $this->bill($paid, $due));
        $this->work();
        $this->assertNotInstanceOf(Refusal::class, $this->bill($unsent, $due));
        $this->assertSame(PaymentsChargeState::Ordered, $this->stored(Charge::class)->where('person_id', $unsent->id)->sole()->state);
        [, $asUnsent] = $this->signedIn(person: $unsent);
        [, $asPaid] = $this->signedIn(person: $paid);

        $this->callOperationFromRead('POST', $this->cancelPath($first), null, $asUnsent)->assertStatus(200);
        $this->work();

        $this->assertSame(PaymentsChargeState::Dropped, $this->stored(Charge::class)->where('person_id', $unsent->id)->sole()->state, 'The renewal not yet sent is dropped.');
        $this->assertSame(PaymentsChargeState::Succeeded, $this->stored(Charge::class)->where('person_id', $paid->id)->sole()->state);
        $this->callOperationFromRead('POST', $this->cancelPath($second), null, $asPaid)->assertStatus(200)->assertJsonPath('standing', 'good')
            ->assertJsonPath('endsOn', MembershipTermDays::lastOf($billingDay, $due));
    }

    #[Group('slow')]
    public function test_canceled_in_grace_its_unpaid_term_has_ended_and_the_job_voids_it_once_the_membership_has_ended(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer(null);
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $this->runHour();
        [$renewal] = $this->renewals($payer);
        $this->onDay(MembershipTermDays::after($due, 2));
        [, $as] = $this->signedIn(person: $payer);
        $line = $this->app->make(LedgerReader::class)->linesOf($renewal)[0];
        $terms = $this->app->make(EndedTerms::class);
        $this->assertFalse($terms->hasEnded($line), 'In grace, the unpaid term is still owed.');

        $this->callOperationFromRead('POST', $this->cancelPath($membership), null, $as)->assertStatus(200)->assertJsonPath('standing', 'grace')->assertJsonPath('endsOn', MembershipTermDays::after($due, 2));

        $this->assertTrue($terms->hasEnded($line), 'Canceled, the unpaid term is not collected.');
        $this->runVoids();
        $this->assertSame(LedgerInvoiceState::Open, $this->app->make(LedgerReader::class)->view($renewal)->state(), 'While the cancel can be taken back the term is left.');
        $this->onDay(MembershipTermDays::after($due, 3));
        $this->runVoids();
        $this->assertSame(LedgerInvoiceState::Void, $this->app->make(LedgerReader::class)->view($renewal)->state(), 'Once the membership has ended the term is voided.');
    }

    /**
     * Work the notices of a membership canceled and kept that are queued about one membership, as the worker
     * would, outside any transaction.
     *
     * @param  Membership  $membership  The membership.
     */
    private function sendNotices(Membership $membership): void
    {
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendMembershipNotice::class]]) : null;
            if ($sent instanceof SendMembershipNotice && $sent->membershipId === $membership->public_id) {
                $sent->handle($this->app->make(MembershipNotices::class));
            }
        }
    }

    /**
     * Run the job that voids ended terms, as the scheduler does.
     */
    private function runVoids(): void
    {
        $this->actors->actingAs(FakeActorContext::job(VoidEndedTerms::key()), fn (): mixed => $this->app->call([new VoidEndedTerms, 'handle']));
    }

    /**
     * The notices of a membership canceled and kept on the job queue about one membership, in the order pushed.
     *
     * @param  Membership  $membership  The membership.
     * @return list<string>
     */
    private function membershipNoticesQueued(Membership $membership): array
    {
        $keys = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendMembershipNotice::class]]) : null;
            if ($sent instanceof SendMembershipNotice && $sent->membershipId === $membership->public_id) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }

    /**
     * How many rows each table of the ledger holds.
     *
     * @return array<string, int>
     */
    private function ledgerRows(): array
    {
        $rows = [];
        foreach (self::LEDGER_TABLES as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return $rows;
    }

    /**
     * The path that cancels a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function cancelPath(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/cancel';
    }

    /**
     * The path that takes a membership's cancellation back.
     *
     * @param  Membership  $membership  The membership.
     */
    private function reactivatePath(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/reactivate';
    }

    /**
     * A membership as stored now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function membership(Membership $membership): Membership
    {
        return $this->stored(Membership::class)->whereKey($membership->id)->firstOrFail();
    }

    /**
     * The holder of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
    }
}
