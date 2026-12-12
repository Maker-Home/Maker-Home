<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\PathRecordResolver;
use App\Models\PaymentReports\RefundOrder;

/**
 * Resolves `refundOrderId` in a path (docs/design.md SEC-10): an order to give money back, by its public
 * id. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class RefundOrderPathResolver implements PathRecordResolver
{
    /**
     * @param  RefundOrders  $orders  The orders.
     */
    public function __construct(private RefundOrders $orders) {}

    /**
     * The order an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?RefundOrder
    {
        return $this->orders->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
