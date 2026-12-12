<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Enums\People\SignInAddressResult;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\Dispute;
use App\Models\PaymentReports\DisputeEvent;
use App\Models\Payments\Charge;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\PaymentReports\DisputeNotices;
use App\Services\PaymentReports\KeptPaymentReports;
use App\Services\PaymentReports\PayerOfDisputeHook;
use App\Services\PaymentReports\PaymentReportTaker;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Payments\PaymentsSettings;
use App\Support\People\UpdateDetailsRequest;
use App\Support\Permissions\StartingRoles;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * What payment plugins report, as the incoming call's worker hands it over inside the call's transaction
 * (docs/design.md INT-16, PAY-10, PAY-11, PAY-20; decisions 27 and 28 of the plan): a report of a charge not
 * settled hands it to its worker, which reads it at the company and settles it once, a report twice
 * included; a report that arrives before the worker's commit holds nothing and the charge settles once; a
 * report that matches no charge is kept once, never with a token, and matched by a later run; a dispute is
 * recorded once, announced, queued while it is open, decided by its newest report, and does nothing to the
 * member, whose payer is told the payment's amount and day, at both their addresses where their messages go to a second; a refund made at the company is on the ledger once; and a method the company updated or removed
 * is brought up to date or ended.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class PaymentReportTakerTest extends PaymentReportsTestCase
{
    public function test_a_report_that_a_pending_charge_succeeded_settles_it_once_through_its_worker(): void
    {
        [$charge, $plugin] = $this->pendingCharge();
        $this->provider->settle($charge->public_id, new \DateTimeImmutable);
        $report = $this->chargeReport($charge->public_id, 'fake-ch-'.$charge->public_id);

        $this->report($plugin, $report, $report);
        $this->assertSame(PaymentsChargeState::Pending, $this->charge($charge)->state, 'The report is a prompt: nothing is settled in the call.');
        $this->assertGreaterThan(0, $this->jobsFor($charge->public_id));
        $this->work();
        $this->report($plugin, $report);
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->charge($charge)->state);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
        $this->assertSame(0, $this->jobsFor($charge->public_id), 'A settled charge is not handed back.');
    }

    public function test_a_report_before_the_workers_commit_holds_nothing_and_the_charge_settles_once(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1800]));
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $this->assertSame(PaymentsChargeState::Sending, $this->charge($charge)->state);

        $this->report($plugin, $this->chargeReport($charge->public_id, 'fake-ch-'.$charge->public_id));
        $this->work();
        $this->assertSame(PaymentsChargeState::Sending, $this->charge($charge)->state, 'The call that sent it is left to answer.');
        $this->assertSame(0, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->report($plugin, $this->chargeReport($charge->public_id, 'fake-ch-'.$charge->public_id));
        $this->work();

        $this->assertSame(PaymentsChargeState::Succeeded, $this->charge($charge)->state);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
        $this->assertSame([$charge->public_id => 1], $this->provider->taken, 'Taken once.');
    }

    public function test_a_report_that_matches_no_charge_is_kept_once_and_matched_by_a_later_run(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1800]));
        $this->provider->actsWithoutAnswering = ['chargePaymentMethod'];
        $this->work();
        $dispute = new PaymentReport(PaymentReportType::Dispute, 'fake-dp-early', new \DateTimeImmutable('-1 minute'), chargeProviderReference: 'fake-ch-'.$charge->public_id, amount: new Money(1800, self::CURRENCY), disputeStatus: PaymentDisputeState::Opened);
        $kept = $this->kept();

        $this->report($plugin, $dispute, $dispute, $this->chargeReport(null, 'fake-ch-never-seen'));
        $this->assertSame($kept + 2, $this->kept(), 'Each report kept once.');
        $this->assertSame(0, $this->stored(Dispute::class)->where('provider_reference', 'fake-dp-early')->count());
        $this->app->make(PaymentReportTaker::class)->takeKeptAgain();
        $this->assertSame($kept + 2, $this->kept(), 'Still nothing to match.');

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settle();
        $this->work();
        $this->assertSame(PaymentsChargeState::Succeeded, $this->charge($charge)->state);
        $this->app->make(PaymentReportTaker::class)->takeKeptAgain();

        $this->assertSame($kept + 1, $this->kept(), 'The dispute is matched and no longer kept.');
        $this->assertSame(1, $this->stored(Dispute::class)->where('provider_reference', 'fake-dp-early')->count());
    }

    #[Group('slow')]
    public function test_a_report_kept_behind_five_hundred_that_never_match_is_still_matched(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $charge = $this->payments->charge($this->ledgerRows->invoice($payer, [1800]));
        $this->work();
        $kept = $this->app->make(KeptPaymentReports::class);
        for ($i = 0; $i < 500; $i++) {
            $kept->keep($plugin, $this->disputeReport('fake-ch-never-'.$this->unknownId()->value, PaymentDisputeState::Opened, '-1 minute'));
        }
        $kept->keep($plugin, $this->disputeReport('fake-ch-'.$charge->public_id, PaymentDisputeState::Opened, '-1 minute'));

        $this->app->make(PaymentReportTaker::class)->takeKeptAgain();

        $this->assertSame(1, $this->stored(Dispute::class)->where('provider_reference', 'fake-dp-'.$charge->public_id)->count(), 'The 501st row is taken again and matches.');
    }

    #[Group('slow')]
    public function test_a_report_kept_past_its_age_is_let_go(): void
    {
        $plugin = $this->fakePlugin();
        $report = $this->disputeReport('fake-ch-never-'.$this->unknownId()->value, PaymentDisputeState::Opened, '-1 minute');
        $this->app->make(KeptPaymentReports::class)->keep($plugin, $report);
        $mine = static fn (): int => DB::table('unmatched_payment_reports')->where('provider_reference', $report->providerReference)->count();
        $this->travel(PaymentReportsSettings::DEFAULT_KEPT_SECONDS - 60)->seconds();
        $this->app->make(PaymentReportTaker::class)->takeKeptAgain();
        $this->assertSame(1, $mine(), 'Still inside its age.');

        $this->travel(120)->seconds();
        $this->app->make(PaymentReportTaker::class)->takeKeptAgain();

        $this->assertSame(0, $mine());
    }

    public function test_a_report_of_a_method_is_never_kept_and_never_writes_its_token(): void
    {
        $plugin = $this->fakePlugin();
        $kept = $this->kept();
        $token = 'fake-pm-unknown-'.bin2hex(random_bytes(4));

        $this->report($plugin, new PaymentReport(PaymentReportType::MethodRemoved, $token, new \DateTimeImmutable));

        $this->assertSame($kept, $this->kept());
        $this->assertSame(0, DB::table('unmatched_payment_reports')->where('provider_reference', $token)->count());
    }

    public function test_a_dispute_is_recorded_once_announced_queued_while_open_and_does_nothing_to_the_member(): void
    {
        $paid = $this->paid([1800]);
        $plugin = $paid['plugin'];
        $charge = $paid['charge'];
        $opened = $this->disputeReport((string) $charge->provider_reference, PaymentDisputeState::Opened, '-2 hours');
        $refunds = $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->count();

        $this->report($plugin, $opened, $opened);
        $dispute = $this->stored(Dispute::class)->where('provider_reference', 'fake-dp-'.$charge->public_id)->sole();
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::Disputes);
        $this->assertNotNull($taskList);
        $this->assertSame(1, $this->hooksAbout('payment.disputed', 'disputeId', $dispute->public_id));
        $this->assertSame(1, $this->stored(DisputeEvent::class)->where('dispute_id', $dispute->id)->count(), 'The same report twice records once.');
        $this->assertNotNull($taskList->reader()->find($dispute->publicId()));
        $this->assertSame($paid['payer']->id, $taskList->reader()->find($dispute->publicId())->person?->id);

        $this->report($plugin, $this->disputeReport((string) $charge->provider_reference, PaymentDisputeState::Won, '-1 hour'));
        $this->assertNull($taskList->reader()->find($dispute->publicId()), 'A decided dispute leaves the list.');
        $this->report($plugin, $this->disputeReport((string) $charge->provider_reference, PaymentDisputeState::Opened, '-3 hours'));
        $this->assertNull($taskList->reader()->find($dispute->publicId()), 'An older report never undoes a newer.');

        $this->assertSame(1, $this->hooksAbout('payment.disputed', 'disputeId', $dispute->public_id));
        $this->assertSame(PaymentsChargeState::Succeeded, $this->charge($charge)->state);
        $this->assertSame($refunds, $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->count());
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($paid['invoice'])->owed(), 'The invoice stays paid.');
    }

    public function test_the_payer_of_a_disputed_payment_is_told_its_amount_and_its_day(): void
    {
        $paid = $this->paid([1800]);
        $charge = $paid['charge'];
        $opened = $this->disputeReport((string) $charge->provider_reference, PaymentDisputeState::Opened, '-2 hours');
        $this->report($paid['plugin'], $opened);
        $dispute = $this->stored(Dispute::class)->where('provider_reference', 'fake-dp-'.$charge->public_id)->sole();
        $row = DB::table('hook_outbox')->where('name', 'payment.disputed')->whereRaw('ids->>? = ?', ['disputeId', $dispute->public_id])->sole(['ids']);
        /** @var array<string, string> $ids */
        $ids = json_decode((string) $row->ids, true, 512, JSON_THROW_ON_ERROR);
        $entry = $this->app->make(NotificationCatalogue::class)->find(DisputeNotices::PAYMENT_DISPUTED);
        $this->assertNotNull($entry);
        $this->assertSame(HookName::PaymentDisputed, $entry->hook);
        $hook = new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), HookName::PaymentDisputed, HookAnnouncement::VERSION, new \DateTimeImmutable, $ids, [], [], null, null, null);

        $targets = $this->app->make(PayerOfDisputeHook::class)->getTargets($entry, $hook);

        $this->assertCount(1, $targets);
        $this->assertSame($paid['payer']->id, $targets[0]->recipient->person?->id);
        $this->assertSame([LedgerAmounts::words(new Money(1800, self::CURRENCY)), $paid['payment']->received_on], [$targets[0]->parameters['amount'], $targets[0]->parameters['paidOn']]);
    }

    public function test_the_payer_of_a_disputed_payment_is_told_at_both_addresses_where_their_messages_go_to_a_second(): void
    {
        $paid = $this->paid([1800]);
        $payer = $paid['payer'];
        $records = $this->app->make(PersonRepository::class);
        $signIn = (string) $records->getEmail($payer)?->value;
        $this->assertSame(SignInAddressResult::Changed, $this->app->make(SignInAddressRepository::class)->changeOwnAddress($payer, $signIn));
        $second = 'second-'.bin2hex(random_bytes(4)).'@example.org';
        DB::transaction(static fn (): Person|Refusal => $records->updateDetails($payer, new UpdateDetailsRequest(changesEmail: true, email: $second)));
        $this->assertTrue($records->confirmEmail($payer, $second));
        $charge = $paid['charge'];
        $this->report($paid['plugin'], $this->disputeReport((string) $charge->provider_reference, PaymentDisputeState::Opened, '-2 hours'));
        $dispute = $this->stored(Dispute::class)->where('provider_reference', 'fake-dp-'.$charge->public_id)->sole();
        $entry = $this->app->make(NotificationCatalogue::class)->find(DisputeNotices::PAYMENT_DISPUTED);
        $this->assertNotNull($entry);
        $hook = new HookAnnouncement($this->app->make(PublicIdGenerator::class)->next(), HookName::PaymentDisputed, HookAnnouncement::VERSION, new \DateTimeImmutable, ['personId' => $payer->public_id, 'disputeId' => $dispute->public_id], [], [], null, null, null);

        $targets = $this->app->make(PayerOfDisputeHook::class)->getTargets($entry, $hook);

        $this->assertSame([[$payer->id, null], [$payer->id, $signIn]], array_map(static fn (NotificationTarget $target): array => [$target->recipient->person?->id, $target->recipient->email], $targets), 'Where their messages go, and by email the address they sign in with.');
        $this->assertSame($targets[0]->parameters, $targets[1]->parameters);
    }

    public function test_the_disputes_task_list_is_the_treasurers(): void
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::Disputes);

        $this->assertNotNull($taskList);
        $this->assertSame(['Disputes', ['Treasurer']], [$taskList->name, $taskList->startingRoles]);
        $this->assertSame(['treasurer'], array_map(static fn (string $name): ?string => StartingRoles::keyOf($name), $taskList->startingRoles));
    }

    public function test_a_refund_made_at_the_company_is_on_the_ledger_once_and_waits_while_one_ordered_here_is_under_way(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        $plugin = $paid['plugin'];
        $made = $this->refundReport((string) $paid['charge']->provider_reference, 'fake-re-at-company', 500);

        $this->report($plugin, $made, $made);
        $refund = $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->sole();
        $this->assertNull($refund->made_by_person_id, 'Made by the system.');
        $this->assertSame(1, $this->hooksAbout('payment.refunded', 'refundId', $refund->public_id));

        $order = $this->confirmed($paid['payment'], 300);
        $this->work();
        $kept = $this->kept();
        $this->report($plugin, $this->refundReport((string) $paid['charge']->provider_reference, 'fake-re-maybe-ours', 300));
        $this->assertSame($kept + 1, $this->kept(), 'It may be the refund under way, so it waits.');
        $this->assertSame(1, $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->count());

        $this->provider->settleRefund($order->public_id, new \DateTimeImmutable);
        $this->report($plugin, new PaymentReport(PaymentReportType::Refund, 'fake-re-'.$order->public_id, new \DateTimeImmutable, $order->public_id, $paid['charge']->provider_reference, PaymentStatus::Succeeded, amount: new Money(300, self::CURRENCY)));
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state, 'A report of a refund ordered here hands it to its worker.');
        $this->assertSame(2, $this->stored(Refund::class)->where('payment_id', $paid['payment']->id)->count());
    }

    public function test_a_method_the_company_updated_is_brought_up_to_date_and_one_it_removed_is_ended(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $saved = $this->fakeMethod();
        $method = $this->payments->savedMethod($payer, $plugin, $saved);
        $removals = $this->stored(MethodRemoval::class)->count();

        $this->report($plugin, new PaymentReport(PaymentReportType::MethodUpdated, $saved->token, new \DateTimeImmutable, method: new SavedPaymentMethod($saved->token, PaymentMethodType::Card, 'Fake', '4242', 3, 2099)));
        $updated = $this->stored(PaymentMethod::class)->whereKey($method->id)->sole();
        $this->assertSame([3, 2099, null], [$updated->expiry_month, $updated->expiry_year, $updated->ended_at]);

        $this->report($plugin, new PaymentReport(PaymentReportType::MethodRemoved, $saved->token, new \DateTimeImmutable));
        $ended = $this->stored(PaymentMethod::class)->whereKey($method->id)->sole();
        $this->assertSame(PaymentsMethodEnd::RemovedAtProvider, $ended->end_reason);
        $this->assertSame($removals, $this->stored(MethodRemoval::class)->count(), 'Nothing is left there to remove.');
    }

    /**
     * A charge pending at the fake company.
     *
     * @return array{0: Charge, 1: InstalledPlugin, 2: Invoice}
     */
    private function pendingCharge(): array
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin, 'pending');
        $invoice = $this->ledgerRows->invoice($payer, [1800]);
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->assertSame(PaymentsChargeState::Pending, $this->charge($charge)->state);

        return [$charge, $plugin, $invoice];
    }

    /**
     * A report that a charge succeeded.
     *
     * @param  ?string  $reference  The system's own id.
     * @param  string  $providerReference  The company's own id.
     */
    private function chargeReport(?string $reference, string $providerReference): PaymentReport
    {
        return new PaymentReport(PaymentReportType::Charge, $providerReference, new \DateTimeImmutable('-1 minute'), $reference, null, PaymentStatus::Succeeded, amount: new Money(1800, self::CURRENCY));
    }

    /**
     * A report of a dispute of a charge.
     *
     * @param  string  $chargeProviderReference  The company's own id for the charge.
     * @param  PaymentDisputeState  $status  Where it stands.
     * @param  string  $when  When, relative to now.
     */
    private function disputeReport(string $chargeProviderReference, PaymentDisputeState $status, string $when): PaymentReport
    {
        return new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $chargeProviderReference), new \DateTimeImmutable($when), chargeProviderReference: $chargeProviderReference, amount: new Money(1800, self::CURRENCY), disputeStatus: $status);
    }

    /**
     * A report of a refund made at the company.
     *
     * @param  string  $chargeProviderReference  The company's own id for the charge.
     * @param  string  $providerReference  The company's own id for the refund.
     * @param  int  $amount  What went back.
     */
    private function refundReport(string $chargeProviderReference, string $providerReference, int $amount): PaymentReport
    {
        return new PaymentReport(PaymentReportType::Refund, $providerReference, new \DateTimeImmutable('-1 minute'), null, $chargeProviderReference, PaymentStatus::Succeeded, amount: new Money($amount, self::CURRENCY));
    }

    /**
     * A charge as stored now.
     *
     * @param  Charge  $charge  The charge.
     */
    private function charge(Charge $charge): Charge
    {
        return $this->stored(Charge::class)->whereKey($charge->id)->sole();
    }

    /**
     * How many reports are kept.
     */
    private function kept(): int
    {
        return DB::table('unmatched_payment_reports')->count();
    }
}
