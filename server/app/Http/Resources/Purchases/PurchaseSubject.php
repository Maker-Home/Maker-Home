<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

use App\Enums\Purchases\PurchaseSubjectType;
use App\Models\Purchases\Purchase;
use App\Support\Contract\Example;

/**
 * What a purchase buys from, as the API gives it (PAY-2, POR-20): a session, a plan or an
 * item, by its id, with its name as it was when the purchase was made.
 */
#[Example(['type' => 'event', 'id' => 'Vc9hM4pQ', 'name' => 'CNC router basics'])]
final readonly class PurchaseSubject
{
    /**
     * @param  PurchaseSubjectType  $type  A session, a plan or an item.
     * @param  string  $id  The session's, the plan's or the item's id.
     * @param  string  $name  The session's title, or the plan's or the item's name.
     */
    public function __construct(
        public PurchaseSubjectType $type,
        public string $id,
        public string $name,
    ) {}

    /**
     * What a purchase buys from.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public static function of(Purchase $purchase): self
    {
        return new self($purchase->subject_type, $purchase->subject_reference, $purchase->subject_name);
    }
}
