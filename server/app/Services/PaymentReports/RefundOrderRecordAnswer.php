<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\PaymentReports\ReadRefundOrder;
use App\Http\Resources\PaymentReports\PaymentReportsRefundOrder;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * An order to refund a payment, as its read gives it, built again under the locks its writes take, in the one
 * order they take them, for the check of a write's `If-Match` (docs/design.md API-26, PAY-10, PAY-16): the
 * lock the worker works a refund under, which settling it by hand takes first ({@see RefundWorker::lockToSettle()});
 * then the ledger lock of the payment's payer and of each payer of the lines it paid, with their rows, which a
 * confirmation takes first ({@see RefundOrders::lockPayersOf()}); then the order's row; then what
 * {@see ReadRefundOrder} answers. While the worker holds its lock past the wait, the order is answered as it is
 * read now, and settling it by hand, which waits for the same lock, is refused. Nothing to a caller without
 * the permission the read declares ({@see ReadPermission}).
 */
final readonly class RefundOrderRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a refund order. */
    public const string PARAMETER = 'refundOrderId';

    /**
     * @param  RefundWorker  $worker  The lock a refund is worked under.
     * @param  RefundOrders  $orders  The payers' locks, and the read's answer.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private RefundWorker $worker,
        private RefundOrders $orders,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the order's locks, and answer it as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, the order among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another write holds a ledger lock too long.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?PaymentReportsRefundOrder
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof RefundOrder || ! $this->reads->holdsFor($caller, ReadRefundOrder::class, $named)) {
            return null;
        }
        $this->worker->lockToSettle($named);
        $this->orders->lockPayersOf(Payment::query()->whereKey($named->payment_id)->firstOrFail());
        $locked = RefundOrder::query()->whereKey($named->id)->lockForUpdate()->first();

        return $locked instanceof RefundOrder ? PaymentReportsRefundOrder::of($this->orders->view($locked)) : null;
    }
}
