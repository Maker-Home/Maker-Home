<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Support\Api\ShownRefusal;

/**
 * What the part <x-feature::billing.donation-line> is given (docs/design.md PAY-18): the address its presses send to, the
 * donations it offers, which one is chosen, its form's idempotency key, the hidden fields each of its forms
 * carries back, and the refusal of its last press.
 */
final readonly class DonationLinePart
{
    /**
     * @param  string  $action  The address a choice sends to with PUT and "No donation" with DELETE.
     * @param  list<array{name: string, prices: list<array{id: string, words: ?string}>}>  $choices  Each
     *                                                                                               donation item given once, with its prices:
     *                                                                                               a set amount in words, or null for a price
     *                                                                                               with no amount of its own ("Other amount").
     * @param  ?string  $chosen  The price chosen, where the page knows it; null otherwise.
     * @param  bool  $given  Whether a donation is on, so "No donation" is offered.
     * @param  string  $key  The idempotency key of its forms.
     * @param  ?ShownRefusal  $refusal  The refusal of its last press; null for none.
     * @param  array<string, string|list<string>>  $fields  Hidden fields each of its forms carries back, by name.
     */
    public function __construct(
        public string $action,
        public array $choices,
        public ?string $chosen,
        public bool $given,
        public string $key,
        public ?ShownRefusal $refusal,
        public array $fields = [],
    ) {}
}
