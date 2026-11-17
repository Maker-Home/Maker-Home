<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

use App\Enums\Purchases\PurchaseSubjectType;
use App\Models\Purchases\Purchase;

/**
 * What a purchase buys from, as the API gives it (docs/design.md PAY-2): an event or a plan, by its id,
 * with its name as it was when the purchase was made.
 */
final readonly class PurchaseSubject
{
    /**
     * @param  PurchaseSubjectType  $type  An event or a plan.
     * @param  string  $id  The event's or the plan's id.
     * @param  string  $name  The event's title or the plan's name.
     */
    public function __construct(
        public PurchaseSubjectType $type,
        public string $id,
        public string $name,
    ) {}

    /**
     * What a purchase buys from; null for a donation's own purchase, which buys from nothing.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public static function of(Purchase $purchase): ?self
    {
        return $purchase->subject_type === null || $purchase->subject_reference === null || $purchase->subject_name === null
            ? null
            : new self($purchase->subject_type, $purchase->subject_reference, $purchase->subject_name);
    }
}
