<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\PaymentReports\PaymentReportsRefundLine;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\PaymentReports\RefundOrderLine;
use App\Services\Payments\StuckAge;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The orders to give money back, as their list reads them (PAY-10, PAY-16): the newest
 * first, kept to some states, to those stuck or not, and to one payment's. Where an order stands is worked out as its read
 * works it out: one stored as awaiting its confirmation has lapsed once the days to confirm it have passed
 * ({@see RefundOrders::lapsedBefore()}), and whether one is stuck is {@see StuckAge}'s. Nothing is stored.
 */
final readonly class RefundOrderList
{
    /**
     * @param  CursorPager  $pager  Pages the orders.
     * @param  RefundOrders  $orders  When an order not confirmed lapses.
     * @param  StuckAge  $stuck  Which orders are stuck.
     */
    public function __construct(
        private CursorPager $pager,
        private RefundOrders $orders,
        private StuckAge $stuck,
    ) {}

    /**
     * One page of the orders, the newest first.
     *
     * @param  list<PaymentReportsRefundState>  $states  Only orders that stand in one of these now; none for every state.
     * @param  ?bool  $stuck  Only those stuck, or only those not; null for both.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?string  $paymentId  Only the orders to give back of the payment of this public id; null for every payment.
     * @return Page<RefundOrder>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(array $states, ?bool $stuck, PageRequest $page, ?string $paymentId = null): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($states, $stuck, $paymentId);

        /** @var Page<RefundOrder>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Where an order stands in the list of orders (ADM-1, PAY-16): the orders on either side,
     * its place and the total, placed by its own row whether or not the filters keep it now.
     *
     * @param  list<PaymentReportsRefundState>  $states  Only orders that stand in one of these now; none for every state.
     * @param  ?bool  $stuck  Only those stuck, or only those not; null for both.
     * @param  RefundOrder  $order  The order.
     * @param  ?string  $paymentId  Only the orders of the payment of this public id; null for every payment.
     * @return Neighbors<RefundOrder>
     */
    public function neighbors(array $states, ?bool $stuck, RefundOrder $order, ?string $paymentId = null): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($states, $stuck, $paymentId);

        /** @var Neighbors<RefundOrder> */
        return $this->pager->neighbors($query, $order);
    }

    /**
     * One page of what an order gives back of each line, in the order the lines were named.
     *
     * @return Page<PaymentReportsRefundLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function linesPage(RefundOrder $order, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = RefundOrderLine::query()->where('refund_order_id', $order->id)->orderBy('position');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        /** @var list<RefundOrderLine> $lines */
        $lines = array_values(array_filter($found->items, static fn (mixed $line): bool => $line instanceof RefundOrderLine));
        $invoiceLines = InvoiceLine::query()->whereIn('id', array_values(array_unique(array_map(static fn (RefundOrderLine $line): int => $line->invoice_line_id, $lines))))->get()->keyBy('id');
        $rows = [];
        foreach ($lines as $line) {
            $invoiceLine = $invoiceLines->get($line->invoice_line_id);
            if ($invoiceLine instanceof InvoiceLine) {
                $rows[] = new PaymentReportsRefundLine($invoiceLine->publicId(), new Money($line->amount, $order->currency));
            }
        }

        return $found->withItems($rows);
    }

    /**
     * The list of orders, as a page of it and an order's neighbors both read it: those the filters keep, the
     * newest first by row key, which holds no null and makes the order total.
     *
     * @param  list<PaymentReportsRefundState>  $states  Only orders that stand in one of these now; none for every state.
     * @param  ?bool  $stuck  Only those stuck, or only those not; null for both.
     * @param  ?string  $paymentId  Only the orders of the payment of this public id; null for every payment.
     * @return Builder<RefundOrder>
     */
    private function listQuery(array $states, ?bool $stuck, ?string $paymentId = null): Builder
    {
        $query = RefundOrder::query();
        if ($paymentId !== null) {
            $query->whereIn('payment_id', Payment::query()->select('id')->where('public_id', $paymentId));
        }
        if ($states !== []) {
            $lapsedBefore = $this->orders->lapsedBefore();
            $query->where(static function (Builder $query) use ($states, $lapsedBefore): void {
                foreach ($states as $state) {
                    $query->orWhere(static function (Builder $query) use ($state, $lapsedBefore): void {
                        match ($state) {
                            PaymentReportsRefundState::Lapsed => $query->where('state', PaymentReportsRefundState::AwaitingConfirmation->value)->where('ordered_at', '<', $lapsedBefore),
                            PaymentReportsRefundState::AwaitingConfirmation => $query->where('state', $state->value)->where('ordered_at', '>=', $lapsedBefore),
                            default => $query->where('state', $state->value),
                        };
                    });
                }
            });
        }
        if ($stuck !== null) {
            $query = $this->stuck->refunds($query, $stuck);
        }

        return $query->orderByDesc('id');
    }
}
