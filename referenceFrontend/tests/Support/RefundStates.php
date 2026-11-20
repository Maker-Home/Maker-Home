<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The four places the server says the money of a purchase paid and not given can be, as a purchase's
 * `refund` field answers them, each with the sentence a buyer's page draws for it. For the tests of the
 * pages that draw a purchase that ended unfulfilled.
 */
final class RefundStates
{
    /**
     * The purchase's `refund` field in one state, of $12.50.
     *
     * @param  string  $state  underWay, refunded, heldAsCredit or releasedAsCredit.
     * @return array{state: string, amount: array{amount: int, currency: string}}
     */
    public static function refund(string $state): array
    {
        return ['state' => $state, 'amount' => ['amount' => 1250, 'currency' => 'USD']];
    }

    /**
     * Each state with the sentence drawn for it.
     *
     * @return array<string, array{string, string}>
     */
    public static function states(): array
    {
        return [
            'underWay' => ['underWay', '$12.50 is being refunded to the payment method you used.'],
            'refunded' => ['refunded', '$12.50 was refunded to the payment method you used.'],
            'heldAsCredit' => ['heldAsCredit', '$12.50 is held as credit until an admin decides.'],
            'releasedAsCredit' => ['releasedAsCredit', '$12.50 was added to your credit.'],
        ];
    }
}
