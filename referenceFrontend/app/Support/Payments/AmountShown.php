<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\ApiClient\Money;
use App\ApiClient\MoneyInput;

/**
 * The amount a page drew from the server's read or preview, as its form carries it back and as the call
 * that charges sends it, `expectedTotal` (docs/design.md EVT-40, PAY-16): the one way every page writes
 * and reads that field. The page works nothing out: it carries the amount the server gave, and the server
 * charges that amount or refuses with `priceChanged`.
 */
final class AmountShown
{
    /**
     * An amount as the form of the page that drew it carries it back: "3500 USD", or "0" for nothing to pay
     * in no currency.
     *
     * @param  Money  $amount  The amount drawn.
     */
    public static function field(Money $amount): string
    {
        return trim($amount->amount.' '.$amount->currency);
    }

    /**
     * The amount drawn as the server takes it back, `expectedTotal`; null for an amount in no currency,
     * which no read of the server gave and so is not sent.
     *
     * @param  Money  $amount  The amount drawn.
     */
    public static function expected(Money $amount): ?MoneyInput
    {
        return $amount->currency === '' ? null : new MoneyInput($amount->amount, $amount->currency);
    }

    /**
     * An amount an answer of the server gave, as a call made at once on the same press sends it back: a
     * press that opens a purchase and starts its checkout sends the total the opening answered.
     *
     * @param  Money  $amount  The amount answered.
     */
    public static function answered(Money $amount): MoneyInput
    {
        return new MoneyInput($amount->amount, $amount->currency);
    }

    /**
     * What a form carried back, as the server takes it: the amount and currency {@see field()} wrote.
     *
     * @param  ?string  $carried  The field's value; null where the form sent none.
     * @return ?MoneyInput Null where the form sent none, or what it sent is not of that form.
     */
    public static function sent(?string $carried): ?MoneyInput
    {
        if ($carried === null || preg_match('/^(0|-?[1-9]\d{0,14}) ([A-Z]{3})$/', $carried, $parts) !== 1) {
            return null;
        }

        return new MoneyInput((int) $parts[1], $parts[2]);
    }
}
