<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Enums\Integrations\PaymentMethodType;
use App\Support\Contract\Example;

/**
 * What may be shown of the saved method renewals are charged to (PAY-3, PAY-32): its
 * display hints, and never its token.
 */
#[Example(['type' => 'card', 'brand' => 'visa', 'lastFour' => '4242', 'expiryMonth' => 8, 'expiryYear' => 2032])]
final readonly class BillingSavedMethodHints
{
    /**
     * @param  PaymentMethodType  $type  What it draws on.
     * @param  ?string  $brand  Its brand as the payment company names it; null where it gave none.
     * @param  ?string  $lastFour  The last four digits of its number; null where the payment company gave none.
     * @param  ?int  $expiryMonth  The month it expires, 1 to 12; null for one that does not.
     * @param  ?int  $expiryYear  The year it expires; null for one that does not.
     */
    public function __construct(
        public PaymentMethodType $type,
        public ?string $brand,
        public ?string $lastFour,
        public ?int $expiryMonth,
        public ?int $expiryYear,
    ) {}
}
