<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Items\RecurringItemState;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Recovery\RecoveryCaseStatus;
use App\Jobs\Recovery\RetryFailedCharges;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Services\Billing\RenewalCases;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Payments\PaymentMethods;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\RecoveryRetries;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\MembershipDetails;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Recovery\RecoveryRetryKeys;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * The billing schedule with the parts it bills for and the part that follows what it fails to collect,
 * all real (docs/design.md PAY-6, PAY-7, PAY-22, PAY-33, SVC-3, SVC-5): a year of dues and a monthly tote
 * walked through the schedule is one charge each month, the holding paid through with it; a renewal of
 * dues and a tote that fails opens a real case for each thing, and each case's retry is ordered on its
 * day and not before; and a yearly member's tote charged alone that fails puts the holding in grace,
 * leaves the membership in good standing, and is left to its case, the holding not undone and its line
 * not voided.
 *
 * The billing base binds the fake of the cases and sets the holdings' handler and follow-ups aside; this
 * one puts the real cases, the holdings' handler of a paid line, the follow-up of a take and the follow-up
 * of a retry back.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class BillingWithHoldingsAndCasesTest extends BillingTestCase
{
    private ItemFixture $items;

    private RecurringItemFixture $holdings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(RecoveryCaseRepository::class);
        $this->app->forgetInstance(RenewalCases::class);
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::ItemTerm, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        $followUps = $this->app->make(ChargeFollowUps::class);
        $followUps->add(PaymentsChargeOrigin::ItemTaken, function (Charge $charge): void {
            $this->app->make(RecurringItems::class)->undoFailedTakes($charge);
        });
        $followUps->add(PaymentsChargeOrigin::RecoveryRetry, function (Charge $charge): void {
            $this->app->make(RecoveryRetries::class)->followUp($charge);
        });
        $this->items = $this->app->make(ItemFixture::class);
        $this->holdings = $this->app->make(RecurringItemFixture::class);
    }

    #[Group('slow')]
    public function test_a_year_of_dues_and_a_monthly_tote_is_one_charge_each_month_and_the_holding_is_paid_through_with_it(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $holding = $this->tote($payer);
        $taken = $this->charges($payer);

        for ($month = 1; $month <= 12; $month++) {
            $this->onDay($billingDay->monthsAfter($today, $month));
            $this->runHour();
        }

        $renewals = $this->charges($payer, PaymentsChargeOrigin::Renewal);
        $this->assertCount(12, $renewals);
        foreach ($renewals as $charge) {
            $this->assertSame([2500 + 3000, PaymentsChargeState::Succeeded], [$charge->amount, $charge->state], 'Dues and the tote are one charge.');
        }
        foreach ($this->renewals($payer) as $invoice) {
            $this->assertSame([InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm], array_map(static fn (InvoiceLine $line): InvoiceLineType => $line->type, $this->linesOf($invoice)));
        }
        $this->assertCount(count($taken) + 12, $this->charges($payer), 'Nothing but the take and the twelve renewals was charged.');
        $last = $billingDay->monthsAfter($today, 12);
        $this->assertSame(MembershipTermDays::lastOf($billingDay, $last), $this->stateOf($holding, $last)['paidThrough']);
        $this->assertSame(RecurringItemState::Active, $this->stateOf($holding, $last)['state']);
    }

    public function test_a_failed_renewal_of_dues_and_a_tote_opens_a_real_case_for_each_and_each_retry_is_ordered_on_its_day(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $membership = $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today));
        $holding = $this->tote($payer);
        $this->savedFake($payer, $this->plugin, 'tryAgainLater');
        $due = $billingDay->monthsAfter($today, 1);

        $this->onDay($due);
        $this->runHour();

        $failed = $this->charges($payer, PaymentsChargeOrigin::Renewal);
        $this->assertCount(1, $failed);
        $this->assertSame(PaymentsChargeState::Failed, $failed[0]->state);
        $cases = $this->openCases($payer);
        $this->assertSame([[InvoiceLineType::MembershipTerm, $membership->public_id], [InvoiceLineType::ItemTerm, $holding->public_id]], array_map(static fn (RecoveryCase $case): array => [$case->type, $case->for_record], $cases), 'One real case for each thing on the charge.');

        $this->onDay(MembershipTermDays::after($due, 2));
        $this->runRetries();
        $this->assertSame([], $this->charges($payer, PaymentsChargeOrigin::RecoveryRetry), 'Nothing is retried before its day.');
        $this->onDay(MembershipTermDays::after($due, 3));
        $this->runRetries();
        $this->runRetries();

        $retries = $this->charges($payer, PaymentsChargeOrigin::RecoveryRetry);
        $this->assertSame(array_map(static fn (RecoveryCase $case): string => RecoveryRetryKeys::onDay($case->public_id, 3), $cases), array_map(static fn (Charge $charge): ?string => $charge->origin_key, $retries), 'Each case is retried once, on day 3.');
        $this->assertSame([$failed[0]->payment_method_id, $failed[0]->payment_method_id], array_map(static fn (Charge $charge): ?int => $charge->payment_method_id, $retries), 'A retry is of the payer\'s own saved method.');
        $this->payAll($payer);
    }

    public function test_a_yearly_member_s_tote_that_fails_alone_puts_the_holding_in_grace_and_never_the_membership(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), $today, MembershipTermDays::lastOfYear($billingDay, $today));
        $holding = $this->tote($payer);
        $this->savedFake($payer, $this->plugin, 'tryAgainLater');
        $due = $billingDay->monthsAfter($today, 1);

        $this->onDay($due);
        $this->runHour();
        $this->onDay(MembershipTermDays::after($due, 1));
        $this->runHour();

        $failed = $this->charges($payer, PaymentsChargeOrigin::Renewal);
        $this->assertSame([[3000, PaymentsChargeState::Failed]], array_map(static fn (Charge $charge): array => [$charge->amount, $charge->state], $failed), 'The tote is charged alone, once.');
        $this->assertSame([[InvoiceLineType::ItemTerm, $holding->public_id]], array_map(static fn (RecoveryCase $case): array => [$case->type, $case->for_record], $this->openCases($payer)));
        $this->assertSame(RecurringItemState::Grace, $this->stateOf($holding, MembershipDetails::addDays($due, 1))['state']);
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($payer)->status, 'The membership stays in good standing.');
        // Told of the schedule's charge as of a take's, the holdings part leaves a renewal it did not raise to its case.
        $this->app->make(RecurringItems::class)->undoFailedTakes($failed[0]);
        $this->assertNull($this->stored(RecurringItem::class)->whereKey($holding->id)->sole()->undone_at, 'The holding is not undone.');
        $this->assertSame(0, $this->stored(InvoiceAdjustment::class)->whereIn('invoice_line_id', $this->stored(ChargeLine::class)->where('charge_id', $failed[0]->id)->select('invoice_line_id'))->count(), 'Its line is not voided.');
        $this->payAll($payer);
    }

    public function test_a_tote_whose_renewal_failed_and_whose_holding_expired_ends_its_case_and_a_card_saved_later_charges_nothing(): void
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $payer = $this->payer();
        $this->paidMembership($payer, $this->planOf(PlanTerm::Yearly, 30000), $today, MembershipTermDays::lastOfYear($billingDay, $today));
        $holding = $this->tote($payer);
        $this->savedFake($payer, $this->plugin, 'tryAgainLater');
        $due = $billingDay->monthsAfter($today, 1);
        $this->onDay($due);
        $this->runHour();
        [$case] = $this->openCases($payer);

        $later = MembershipDetails::addDays($due, 120);
        $this->onDay($later);
        $this->assertSame(RecurringItemState::Expired, $this->stateOf($holding, $later)['state']);
        $charges = count($this->charges($payer));
        $method = $this->app->make(PaymentMethods::class)->savedFor($payer);
        $this->assertInstanceOf(PaymentMethod::class, $method);
        DB::transaction(function () use ($method): void {
            $this->app->make(RecoveryRetries::class)->onSavedMethod($method);
        });
        $this->work();

        $this->assertSame($charges, count($this->charges($payer)), 'A card saved months later charges nothing for the tote that ended.');
        $this->assertSame(RecoveryCaseStatus::Ended, $this->app->make(RecoveryReader::class)->standing($case));
        $this->assertSame([], $this->openCases($payer));
    }

    /**
     * A monthly tote the payer takes today, its take charged and carried out.
     *
     * @param  Person  $payer  Who takes it and pays.
     */
    private function tote(Person $payer): RecurringItem
    {
        $term = $this->items->term($this->items->item(yearly: 30000, monthly: 3000, numbered: false), PlanTerm::Monthly);
        $taken = $this->holdings->taken($payer, $term);
        $this->work();

        return $taken->holding ?? throw new \LogicException('A recurring price makes a recurring item.');
    }

    /**
     * A payer's charges, the oldest first, of one origin or of all.
     *
     * @param  Person  $payer  The payer.
     * @param  ?PaymentsChargeOrigin  $origin  The origin; every one when null.
     * @return list<Charge>
     */
    private function charges(Person $payer, ?PaymentsChargeOrigin $origin = null): array
    {
        $query = $this->stored(Charge::class)->where('person_id', $payer->id)->orderBy('id');
        if ($origin !== null) {
            $query->where('origin', $origin->value);
        }

        return array_values($query->get()->all());
    }

    /**
     * A payer's open cases, the oldest first.
     *
     * @param  Person  $payer  The payer.
     * @return list<RecoveryCase>
     */
    private function openCases(Person $payer): array
    {
        return $this->app->make(RecoveryReader::class)->openCasesOf($payer->id);
    }

    /**
     * Where a holding stands on a day, and its last paid day.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  string  $day  The day, `Y-m-d`.
     * @return array{state: RecurringItemState, paidThrough: ?string}
     */
    private function stateOf(RecurringItem $holding, string $day): array
    {
        $details = $this->app->make(RecurringItemReader::class)->view($holding)->details;

        return ['state' => $details->stateOn($day), 'paidThrough' => $details->paidThrough];
    }

    /**
     * Run the job that orders the retries due, as the scheduler does, and carry out what it ordered.
     */
    private function runRetries(): void
    {
        $this->actors->actingAs(FakeActorContext::job(RetryFailedCharges::key()), fn (): mixed => $this->app->call([new RetryFailedCharges, 'handle']));
        $this->work();
    }

    /**
     * Pay what the payer still owes, so the cases are over and their messages are due to nobody when a
     * later test runs the steps of sequences.
     *
     * @param  Person  $payer  The payer.
     */
    private function payAll(Person $payer): void
    {
        foreach ($this->stored(Invoice::class)->where('payer_person_id', $payer->id)->orderBy('id')->get() as $invoice) {
            if ($this->app->make(LedgerReader::class)->view($invoice)->owed() > 0) {
                $this->ledgerRows->pay($invoice);
            }
        }
        $this->assertSame([], $this->openCases($payer));
    }
}
