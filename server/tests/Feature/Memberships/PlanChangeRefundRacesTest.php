<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\PaymentReports\RefundHolds;
use App\Services\PaymentReports\RefundOrders;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChangePreview;
use App\Support\Payments\ChargeFollowUps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Support\Memberships\ConcurrentPlanChangeRefund;

/**
 * The refund of a move down made now, sent together with what could take the same money (docs/design.md
 * PAY-41, PAY-10, PAY-16, R645): each runs in a process of its own, released together from a gate, so they
 * truly meet. Two admins moving the same membership down at once make one change and one refund order. A
 * change and an ordinary refund of the term's payment at once never order back more than the payment took.
 * The worker recording the refund and a billing run spending credit at once leave the credit held to the
 * refund, so the refund takes it whole and nothing of it is spent.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PlanChangeRefundRacesTest extends BillingTestCase
{
    use TermsPaidThroughAPlugin;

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
        $expected = [RefusalCode::Malformed->value, $orders[0]];
        sort($answers);
        sort($expected);
        $this->assertSame($expected, $answers, 'The second finds the plan changed already, and the refund it was shown gone.');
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

        $changed = ! in_array($change, [RefusalCode::RefundUnderWay->value, RefusalCode::RefundTooLarge->value], true);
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
        $change = $this->app->make(MembershipPlanChanges::class)->change($term['membership'], $term['to'], PlanChangeTimeframe::Now, $term['today'], new Money($refund, self::CURRENCY), $this->people->person(), true, true);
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

    /**
     * What the review of a move down made now of a term shows is refunded to the card.
     *
     * @param  array{membership: Membership, to: Plan}  $term  The term.
     */
    private function refundShown(array $term): int
    {
        $preview = $this->app->make(MembershipPlanChanges::class)->preview($term['membership'], $term['to'], true, true);
        $this->assertInstanceOf(PlanChangePreview::class, $preview);
        $this->assertGreaterThan(0, $preview->refundAmount);

        return $preview->refundAmount;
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
