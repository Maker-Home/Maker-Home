<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Support\Api\ShownRefusal;

/**
 * What the part <x-feature::billing.discount-code> is given where a page holds it in an object of its own words (a session's
 * held seats): the address its presses send to, whether the purchase has a code applied, as the server
 * answered it last, its form's idempotency key and the refusal of its last press. What that press did is
 * said by the page's notice (<x-notices>).
 */
final readonly class DiscountCodePart
{
    /**
     * @param  string  $action  The address Apply sends to with PUT and Remove with DELETE.
     * @param  bool  $applied  Whether a code is applied (`discountCodeApplied`).
     * @param  string  $key  The idempotency key of its form.
     * @param  ?ShownRefusal  $refusal  The server's refusal of its last press; null for none.
     */
    public function __construct(
        public string $action,
        public bool $applied,
        public string $key,
        public ?ShownRefusal $refusal,
    ) {}
}
