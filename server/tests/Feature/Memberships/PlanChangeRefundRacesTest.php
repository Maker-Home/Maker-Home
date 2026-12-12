<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Memberships\PlanTerm;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\PaymentReports\RefundHolds;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChangePreview;
use App\Support\Payments\ChargeFollowUps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Support\Memberships\ConcurrentPlanChangeRefund;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * The refund of a move down made now, sent together with what could take the same money (docs/design.md
 * PAY-41, PAY-10, PAY-16, R645): each runs in a process of its own, released together from a gate, so they
 * truly meet. Two admins moving the same membership down at once make one change and one refund order, and
 * two moving it up at once make one change and order one charge of the payer's saved method (PAY-16). A
 * change and an ordinary refund of the term's payment at once never order back more than the payment took.
 * The worker recording the refund and a billing run spending credit at once leave the credit held to the
 * refund, so the refund takes it whole and nothing of it is spent. A change and a void of the term's line, a
 * part refund of the term's payment or a refund of a household's former payer's payment of it, and a void and
 * a refund of what the change left of the line, each sent together, give the line back no more than it
 * charged (PAY-42, R645): every one takes the lock of every payer of the line first. A refund recorded as
 * made outside that names the term's line, sent with an ordered refund of the same line or with the
 * confirmation of one, leaves exactly one of them standing, and the line is never refunded for more than
 * was left of it (PAY-10). A billing run of the payer's account, sent with a move down made now, an ordinary
 * refund of the term's payment, a void of the term's line, the worker recording a charge's payment or a move
 * up made now, takes turns with it and both finish; so does the worker recording a failed charge of a move up,
 * whose follow-up voids its invoice, sent with the worker recording another charge's payment for the same
 * payer or with another change of the plan: each takes the payer's payment-methods lock, then the ledger
 * locks, then the rows ({@see Ledger}). The worker recording that failed charge, meeting a write that holds
 * the payer's ledger lock, waits for it holding no lock of the payer's row.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PlanChangeRefundRacesTest extends BillingTestCase
{
    use TermsPaidThroughAPlugin;

    /** How long a test waits for a process to wait on a lock, in seconds. */
    private const float MOST_WAIT_SECONDS = 20.0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::PlanChangeCharge, fn (): PlanChangePaidLines => $this->app->make(PlanChangePaidLines::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::MembershipChange, function (Charge $charge): void {
            $this->app->make(MembershipPlanChanges::class)->chargeEnded($charge);
        });
    }

    public function test_two_admins_moving_down_at_once_make_one_change_and_one_refund_order(): void
    {
        $term = $this->paidThroughPlugin();
        $refund = $this->refundShown($term);
        $values = [$term['membership']->public_id, $this->people->person()->public_id, $term['to']->public_id, (string) $refund];

        $answers = $this->runTogether([['moveDownNow', $values], ['moveDownNow', [...$values]]]);

        $orders = $this->stored(RefundOrder::class)->where('payment_id', $term['payment']->id)->pluck('public_id')->all();
        $this->assertCount(1, $orders, 'One refund order.');
        $expected = [RefusalCode::InvalidArgument->value, $orders[0]];
        sort($answers);
        sort($expected);
        $this->assertSame($expected, $answers, 'The second finds the plan changed already, and the refund it was shown gone.');
        $this->assertSame(1, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count());
    }

    public function test_two_admins_moving_up_at_once_make_one_change_and_order_one_charge(): void
    {
        $term = $this->paidThroughPlugin();
        $up = $this->planOf(PlanTerm::Monthly, 4000);
        $charges = $this->stored(Charge::class)->where('person_id', $term['payer']->id)->count();
        $values = [$term['membership']->public_id, $this->people->person()->public_id, $up->public_id];

        $answers = $this->runTogether([['moveUpNow', $values], ['moveUpNow', [...$values]]]);

        $newest = $this->stored(Charge::class)->where('person_id', $term['payer']->id)->orderByDesc('id')->first();
        $this->assertSame($charges + 1, $this->stored(Charge::class)->where('person_id', $term['payer']->id)->count(), 'One charge is ordered: '.implode(', ', $answers));
        $expected = [RefusalCode::PlanChangeWaiting->value, (string) $newest?->public_id];
        sort($answers);
        sort($expected);
        $this->assertSame($expected, $answers, 'The second finds the first change waiting on its charge.');
        $this->assertSame(1, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count());
    }

    public function test_the_change_and_an_ordinary_refund_of_the_term_s_payment_at_once_never_order_back_more_than_it_took(): void
    {
        $term = $this->paidThroughPlugin();
        $refund = $this->refundShown($term);
        $admin = $this->people->person()->public_id;

        [$change, $ordinary] = $this->runTogether([
            ['moveDownNow', [$term['membership']->public_id, $admin, $term['to']->public_id, (string) $refund]],
            ['orderRefund', [$term['payment']->public_id, $admin, '2500']],
        ]);

        // The change refused finds the refund held, too large, or no longer the refund it was shown.
        $changed = ! in_array($change, [RefusalCode::RefundUnderWay->value, RefusalCode::RefundTooLarge->value, RefusalCode::InvalidArgument->value], true);
        $this->assertNotSame($changed, $ordinary === 'ordered', "Exactly one of them orders money back: {$change}, {$ordinary}.");
        $held = (int) $this->stored(RefundOrder::class)->where('payment_id', $term['payment']->id)->whereIn('state', RefundHolds::underWay())->sum('amount');
        $this->assertLessThanOrEqual(2500, $held, 'Never more than the payment took.');
        $this->assertSame(2500 - $held, $this->app->make(RefundOrders::class)->stillHolds($term['payment']));
        $this->assertSame($changed ? 1 : 0, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count(), 'A change refused writes nothing.');
    }

    public function test_the_worker_and_a_billing_run_at_once_leave_the_held_credit_to_the_refund(): void
    {
        $term = $this->paidThroughPlugin();
        $refund = $this->refundShown($term);
        $change = $this->app->make(MembershipPlanChanges::class)->change($term['membership'], $term['to'], PlanChangeTimeframe::Now, $term['today'], new Money($refund, self::CURRENCY), ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $term['membership'], $term['to'], PlanChangeTimeframe::Now), ActedBy::person($this->people->person()), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $order = $this->stored(RefundOrder::class)->whereKey($change->refund_order_id)->sole();
        DB::table('jobs')->where('queue', $this->queue)->delete();
        $credit = $this->stored(Credit::class)->whereKey($order->credit_id)->sole();
        $invoice = $this->ledgerRows->invoice($term['payer'], [1000]);
        $this->assertInstanceOf(Invoice::class, $invoice);

        $answers = $this->runTogether([['carryOutRefund', [$order->public_id]], ['spendCredit', [$invoice->public_id]]]);

        $this->assertSame(['worked', '0'], $answers, 'The run spent nothing of the credit held.');
        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->stored(RefundOrder::class)->whereKey($order->id)->sole()->state);
        $recorded = $this->stored(Refund::class)->where('reference', $order->public_id)->sole();
        $this->assertSame([$refund, 0, 0], [(int) $this->stored(RefundCredit::class)->where('refund_id', $recorded->id)->where('credit_id', $credit->id)->sum('amount'), $this->stored(RefundLine::class)->where('refund_id', $recorded->id)->count(), $recorded->unapplied_amount], 'The refund took the credit whole, and nothing of the term\'s line.');
        $this->assertSame(0, $this->stored(PaymentAllocation::class)->where('credit_id', $credit->id)->count());
        $this->assertSame(1000, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_the_change_and_a_void_of_the_whole_term_s_line_at_once_never_give_back_more_than_it_charged(): void
    {
        $term = $this->paidThroughPlugin();
        $refund = $this->refundShown($term);
        $admin = $this->people->person()->public_id;

        [$change, $void] = $this->runTogether([
            ['moveDownNow', [$term['membership']->public_id, $admin, $term['to']->public_id, (string) $refund]],
            ['voidLine', [$term['line']->public_id, '2500']],
        ]);

        $figures = $this->app->make(LedgerReader::class)->figures([$term['line']->id])[$term['line']->id];
        $this->assertLessThanOrEqual(2500, $figures->voided + $figures->credited, "The term's line gives back no more than it charged: {$change}, {$void}.");
        if ($void === 'voided') {
            $this->assertSame([2500, 0], [$figures->voided, $figures->credited], 'The void came first: no credit line names the line voided.');
        } else {
            $this->assertSame(RefusalCode::NothingOwed->value, $void, 'The change came first: the void of the whole is refused.');
            $this->assertGreaterThan(0, $figures->credited);
        }
    }

    public function test_the_change_and_a_part_refund_of_the_term_s_payment_at_once_never_give_back_more_than_the_line_charged(): void
    {
        $term = $this->paidThroughPlugin();
        $refund = $this->refundShown($term);
        $admin = $this->people->person()->public_id;

        [$change, $ordinary] = $this->runTogether([
            ['moveDownNow', [$term['membership']->public_id, $admin, $term['to']->public_id, (string) $refund]],
            ['orderRefund', [$term['payment']->public_id, $admin, '1000']],
        ]);

        $this->assertOneGivesBack($term, $change, $ordinary);
    }

    public function test_the_change_and_a_refund_of_a_former_payer_s_payment_of_the_term_at_once_never_give_back_more_than_the_line_charged(): void
    {
        $term = $this->householdTermPaidByFormerPayer();
        $this->assertSame(0, $this->refundShown($term, false), 'The former payer\'s card is not refunded by the change.');
        $admin = $this->people->person()->public_id;

        [$change, $ordinary] = $this->runTogether([
            ['moveDownNow', [$term['membership']->public_id, $admin, $term['to']->public_id, '0']],
            ['orderRefund', [$term['payment']->public_id, $admin, '1000']],
        ]);

        $this->assertOneGivesBack($term, $change, $ordinary);
    }

    public function test_a_void_and_a_refund_of_what_is_left_of_the_term_s_line_after_a_change_at_once_give_it_back_once(): void
    {
        $term = $this->paidThroughPlugin('neverWorks');
        $refund = $this->refundShown($term);
        $change = $this->app->make(MembershipPlanChanges::class)->change($term['membership'], $term['to'], PlanChangeTimeframe::Now, $term['today'], new Money($refund, self::CURRENCY), ShownPlanChange::of($this->app->make(MembershipPlanChanges::class), $term['membership'], $term['to'], PlanChangeTimeframe::Now), ActedBy::person($this->people->person()), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        $rest = $this->app->make(LedgerReader::class)->figures([$term['line']->id])[$term['line']->id]->standing();
        $this->assertGreaterThan(0, $rest);
        DB::table('jobs')->where('queue', $this->queue)->delete();
        $admin = $this->people->person()->public_id;

        [$void, $ordinary] = $this->runTogether([
            ['voidLine', [$term['line']->public_id, (string) $rest]],
            ['orderRefund', [$term['payment']->public_id, $admin, (string) $rest]],
        ]);

        $this->assertNotSame($void === 'voided', $ordinary === 'ordered', "Exactly one gives the rest back: {$void}, {$ordinary}.");
        $this->assertContains($void === 'voided' ? $ordinary : $void, [RefusalCode::RefundTooLarge->value, RefusalCode::RefundUnderWay->value, RefusalCode::NothingOwed->value]);
        $figures = $this->app->make(LedgerReader::class)->figures([$term['line']->id])[$term['line']->id];
        $this->assertLessThanOrEqual(2500, $figures->voided + $figures->credited + $this->heldOfLine($term['line']));
    }

    public function test_an_outside_refund_naming_the_line_and_an_ordered_refund_of_it_at_once_never_refund_it_for_more_than_was_left(): void
    {
        $term = $this->paidThroughPlugin();
        $admin = $this->people->person()->public_id;

        [$outside, $ordered] = $this->runTogether([
            ['recordExternalRefund', [$term['payment']->public_id, $admin, $term['line']->public_id, '2500']],
            ['orderRefund', [$term['payment']->public_id, $admin, '2500', $term['line']->public_id]],
        ]);

        $this->assertOneRefundsTheLine($term, $outside === 'recorded', $ordered === 'ordered', [$outside, $ordered]);
    }

    public function test_an_outside_refund_naming_the_line_and_the_confirmation_of_an_order_of_it_at_once_never_refund_it_for_more_than_was_left(): void
    {
        $term = $this->paidThroughPlugin();
        $admin = $this->people->person();
        $order = $this->app->make(RefundOrders::class)->order($term['payment'], new Money(2500, self::CURRENCY), [['lineId' => $term['line']->public_id, 'amount' => 2500]], 'An ordinary refund.', ActedBy::person($admin));
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertSame(0, $this->heldOfLine($term['line']), 'An order not confirmed holds nothing yet.');

        [$outside, $confirmed] = $this->runTogether([
            ['recordExternalRefund', [$term['payment']->public_id, $admin->public_id, $term['line']->public_id, '2500']],
            ['confirmRefund', [$order->public_id, $admin->public_id]],
        ]);

        $this->assertOneRefundsTheLine($term, $outside === 'recorded', $confirmed === 'confirmed', [$outside, $confirmed]);
    }

    public function test_a_billing_run_and_a_move_down_now_at_once_both_finish(): void
    {
        $term = $this->paidThroughPlugin();
        $refund = $this->refundShown($term);

        [$bill, $change] = $this->runTogether([
            ['bill', [$term['payer']->public_id, $term['today']]],
            ['moveDownNow', [$term['membership']->public_id, $this->people->person()->public_id, $term['to']->public_id, (string) $refund]],
        ]);

        $order = $this->stored(RefundOrder::class)->where('payment_id', $term['payment']->id)->value('public_id');
        $this->assertSame([RefusalCode::NothingOwed->value, $order], [$bill, $change], 'Nothing falls due mid-term, and the change orders its refund.');
    }

    public function test_a_billing_run_and_an_ordinary_refund_at_once_both_finish(): void
    {
        $term = $this->paidThroughPlugin();

        $answers = $this->runTogether([
            ['bill', [$term['payer']->public_id, $term['today']]],
            ['orderRefund', [$term['payment']->public_id, $this->people->person()->public_id, '2500']],
        ]);

        $this->assertSame([RefusalCode::NothingOwed->value, 'ordered'], $answers);
    }

    public function test_a_billing_run_and_a_void_of_the_term_s_line_at_once_both_finish(): void
    {
        $term = $this->paidThroughPlugin();

        $answers = $this->runTogether([
            ['bill', [$term['payer']->public_id, $term['today']]],
            ['voidLine', [$term['line']->public_id, '2500']],
        ]);

        $this->assertSame([RefusalCode::NothingOwed->value, 'voided'], $answers);
    }

    public function test_a_billing_run_and_the_worker_recording_a_charge_s_payment_at_once_both_finish(): void
    {
        $term = $this->paidThroughPlugin();
        $methods = $this->app->make(PaymentMethods::class);
        $method = $methods->savedFor($term['payer']);
        $this->assertNotNull($method);
        $invoice = $this->ledgerRows->invoice($term['payer'], [1000]);
        $this->assertInstanceOf(Invoice::class, $invoice);
        $charge = $this->payments->charge($invoice);
        DB::table('jobs')->where('queue', $this->queue)->delete();

        $answers = $this->runTogether([
            ['bill', [$term['payer']->public_id, $term['today']]],
            ['carryOutCharge', [$charge->public_id, $methods->tokenOf($method)]],
        ]);

        $this->assertSame([RefusalCode::NothingOwed->value, 'worked'], $answers);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $charge->public_id)->count(), 'The charge\'s payment is recorded once.');
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    public function test_a_billing_run_and_a_move_up_now_at_once_both_finish(): void
    {
        $term = $this->paidThroughPlugin();
        $up = $this->planOf(PlanTerm::Monthly, 4000);

        [$bill, $change] = $this->runTogether([
            ['bill', [$term['payer']->public_id, $term['today']]],
            ['moveUpNow', [$term['membership']->public_id, $this->people->person()->public_id, $up->public_id]],
        ]);

        $newest = $this->stored(Charge::class)->where('person_id', $term['payer']->id)->orderByDesc('id')->value('public_id');
        $this->assertSame([RefusalCode::NothingOwed->value, $newest], [$bill, $change], 'Nothing falls due mid-term, and the change orders its charge.');
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    public function test_a_failed_move_up_s_charge_and_another_charge_s_payment_for_the_same_payer_recorded_at_once_both_finish(): void
    {
        ['term' => $term, 'failing' => $failing, 'methods' => $methods] = $this->moveUpCharged();
        $invoice = $this->ledgerRows->invoice($term['payer'], [1000]);
        $this->assertInstanceOf(Invoice::class, $invoice);
        $other = $this->payments->charge($invoice);
        DB::table('jobs')->where('queue', $this->queue)->delete();
        $method = $methods->savedFor($term['payer']);
        $this->assertNotNull($method);

        $answers = $this->runTogether([
            ['carryOutCharge', [$failing->public_id, '']],
            ['carryOutCharge', [$other->public_id, $methods->tokenOf($method)]],
        ]);

        $this->assertSame(['worked', 'worked'], $answers);
        $this->assertSame([PaymentsChargeState::Failed, PaymentsChargeState::Succeeded], [$this->stored(Charge::class)->whereKey($failing->id)->sole()->state, $this->stored(Charge::class)->whereKey($other->id)->sole()->state]);
        $this->assertSame(PlanChangeState::Failed, $this->stored(MembershipPlanChange::class)->where('charge_id', $failing->id)->sole()->state, 'The failed change\'s follow-up ran.');
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    public function test_a_failed_move_up_s_charge_recorded_and_another_change_of_the_plan_at_once_both_finish(): void
    {
        ['term' => $term, 'failing' => $failing] = $this->moveUpCharged();
        $higher = $this->planOf(PlanTerm::Monthly, 5000);

        [$worked, $change] = $this->runTogether([
            ['carryOutCharge', [$failing->public_id, '']],
            ['moveUpNow', [$term['membership']->public_id, $this->people->person()->public_id, $higher->public_id]],
        ]);

        $this->assertSame('worked', $worked);
        $this->assertSame(PlanChangeState::Failed, $this->stored(MembershipPlanChange::class)->where('charge_id', $failing->id)->sole()->state);
        $newest = $this->stored(Charge::class)->where('person_id', $term['payer']->id)->orderByDesc('id')->value('public_id');
        $this->assertContains($change, [RefusalCode::PlanChangeWaiting->value, $newest], 'Either the change found the first waiting on its charge, or it came after the failure and ordered its own.');
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    public function test_the_worker_recording_a_failed_move_up_s_charge_that_meets_a_write_holding_the_ledger_lock_waits_before_it_takes_the_payer_s_row(): void
    {
        ['term' => $term, 'failing' => $failing] = $this->moveUpCharged();
        $payer = $term['payer'];
        $gate = 'test.gate:planChangeRefund-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', ConcurrentPlanChangeRefund::command('carryOutCharge', [$failing->public_id, ''], self::CURRENCY, $this->folders->root, CarbonImmutable::now()->format(\DATE_ATOM), $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The worker did not get ready.');
        // A write that holds the payer's ledger lock and then takes the payer's row, as the recording of
        // another of the payer's charges, a change of plan or a merge does.
        $write = $this->connection();
        $write->beginTransaction();
        $write->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute([Ledger::payerLock($payer->id)]);

        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waited = $this->waitsOnALock($write);
        $row = $write->prepare('SELECT count(*) FROM (SELECT id FROM people WHERE id = ? FOR NO KEY UPDATE SKIP LOCKED) AS free');
        $row->execute([$payer->id]);
        $free = (int) $row->fetchColumn() === 1;
        $write->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), "The worker failed: {$answer} {$errors}");
        $this->assertTrue($waited, 'The worker waited for the ledger lock.');
        $this->assertTrue($free, 'While it waits for the ledger lock, the worker holds no lock of the payer\'s row, so the write can take it.');
        $this->assertSame(['', 'worked'], [$errors, $answer]);
        $this->assertSame(PlanChangeState::Failed, $this->stored(MembershipPlanChange::class)->where('charge_id', $failing->id)->sole()->state, 'The failed change\'s follow-up ran.');
        DB::table('jobs')->where('queue', $this->queue)->delete();
    }

    /**
     * A term paid through the plugin and a move up made now whose charge is ordered and not yet worked, its
     * job taken off the queue for a process of its own.
     *
     * @return array{term: array{payer: Person, membership: Membership, today: string}, failing: Charge, methods: PaymentMethods}
     */
    private function moveUpCharged(): array
    {
        $term = $this->paidThroughPlugin();
        $changes = $this->app->make(MembershipPlanChanges::class);
        $up = $this->planOf(PlanTerm::Monthly, 4000);
        $change = $changes->change($term['membership'], $up, null, $term['today'], null, ShownPlanChange::of($changes, $term['membership'], $up, null), ActedBy::person($this->people->person()), true, true);
        $this->assertInstanceOf(MembershipPlanChange::class, $change);
        DB::table('jobs')->where('queue', $this->queue)->delete();

        return ['term' => $term, 'failing' => $this->stored(Charge::class)->whereKey($change->charge_id)->sole(), 'methods' => $this->app->make(PaymentMethods::class)];
    }

    /**
     * Hold that exactly one of an outside refund and an ordered one gave the term's line back, that the other
     * was refused as too large or as a refund under way, and that what refunds gave back of the line and what
     * refunds under way hold of it is no more than the line charged.
     *
     * @param  array{line: InvoiceLine, payment: Payment}  $term  The term.
     * @param  bool  $recorded  Whether the outside refund was recorded.
     * @param  bool  $ordered  Whether the order stands.
     * @param  list<string>  $answers  What each printed.
     */
    private function assertOneRefundsTheLine(array $term, bool $recorded, bool $ordered, array $answers): void
    {
        $said = implode(', ', $answers);
        $this->assertNotSame($recorded, $ordered, "Exactly one of them stands: {$said}.");
        $this->assertContains($recorded ? $answers[1] : $answers[0], [RefusalCode::RefundTooLarge->value, RefusalCode::RefundUnderWay->value], $said);
        $refunded = (int) $this->stored(RefundLine::class)->where('invoice_line_id', $term['line']->id)->sum('amount');
        $this->assertSame($recorded ? [2500, 0] : [0, 2500], [$refunded, $this->heldOfLine($term['line'])], $said);
        $this->assertLessThanOrEqual(2500, $refunded + $this->heldOfLine($term['line']), 'Never more than was left of the line.');
    }

    /**
     * Hold that exactly one of a change and an ordinary refund of the term's payment gave money back, and that
     * the term's line, by what the change's credit line gave back and what refunds under way hold of it, gives
     * back no more than it charged.
     *
     * @param  array{line: InvoiceLine, membership: Membership}  $term  The term.
     * @param  string  $change  What the change printed.
     * @param  string  $ordinary  What the ordinary refund printed.
     */
    private function assertOneGivesBack(array $term, string $change, string $ordinary): void
    {
        // The change refused finds the refund held, too large, or no longer the refund it was shown.
        $changed = ! in_array($change, [RefusalCode::RefundUnderWay->value, RefusalCode::RefundTooLarge->value, RefusalCode::InvalidArgument->value], true);
        $this->assertNotSame($changed, $ordinary === 'ordered', "Exactly one of them gives money back: {$change}, {$ordinary}.");
        $figures = $this->app->make(LedgerReader::class)->figures([$term['line']->id])[$term['line']->id];
        $this->assertLessThanOrEqual(2500, $figures->credited + $this->heldOfLine($term['line']), 'Never more than the line charged.');
        $this->assertSame($changed ? 1 : 0, $this->stored(MembershipPlanChange::class)->where('membership_id', $term['membership']->id)->count(), 'A change refused writes nothing.');
    }

    /**
     * What refunds under way hold of a line.
     *
     * @param  InvoiceLine  $line  The line.
     */
    private function heldOfLine(InvoiceLine $line): int
    {
        return $this->app->make(RefundHolds::class)->getHeld($line);
    }

    /**
     * What the review of a move down made now of a term shows is refunded to the card.
     *
     * @param  array{membership: Membership, to: Plan}  $term  The term.
     * @param  bool  $toTheCard  Whether some of it must go back to the card.
     */
    private function refundShown(array $term, bool $toTheCard = true): int
    {
        $preview = $this->app->make(MembershipPlanChanges::class)->preview($term['membership'], $term['to'], true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        if ($toTheCard) {
            $this->assertGreaterThan(0, $preview->refundAmount);
        }

        return $preview->refundAmount;
    }

    /**
     * A connection of its own to the run's database, outside the framework's.
     */
    private function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Whether another session of the run's database comes to wait on a lock while a connection holds one,
     * asked again until it does or the time runs out.
     *
     * @param  \PDO  $holder  The connection that holds it, which is not counted.
     */
    private function waitsOnALock(\PDO $holder): bool
    {
        $pid = $holder->prepare('SELECT pg_backend_pid()');
        $pid->execute();
        $own = (int) $pid->fetchColumn();
        $asked = $this->connection()->prepare('SELECT count(*) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE NOT l.granted AND a.datname = current_database() AND l.pid <> ?');
        $until = hrtime(true) + (int) (self::MOST_WAIT_SECONDS * 1e9);
        while (hrtime(true) < $until) {
            $asked->execute([$own]);
            if ((int) $asked->fetchColumn() > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run pieces of work from several processes at once, at the test's moment, and give what each printed.
     *
     * @param  list<array{0: string, 1: list<string>}>  $work  Each piece and what it is given.
     * @return list<string> In the order of the pieces.
     */
    private function runTogether(array $work): array
    {
        $gate = 'test.gate:planChangeRefund-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $moment = CarbonImmutable::now()->format(\DATE_ATOM);
        $started = [];
        foreach ($work as [$piece, $values]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentPlanChangeRefund::command($piece, $values, self::CURRENCY, $this->folders->root, $moment, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
