<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * The one comparison of what a call would charge with the amount its caller was shown, `expectedTotal`
 * (docs/design.md EVT-40, PAY-16): a call charges only an amount a read or a preview gave its caller
 * first. Each operation asks it under the locks its charge takes, after every other refusal of the act and
 * once the amount is worked out, before anything is written, so no price changes between the two.
 */
final class ShownTotal
{
    /**
     * The refusal of a call whose amount is not the one shown, or null where it is: the same to the minor
     * unit and in the same currency, or 0 against 0 in any currency. The refusal says and carries what the
     * call would charge.
     *
     * @param  Money  $shown  The amount the caller was shown.
     * @param  int  $total  What the call would charge, tax included, in minor units; 0 where it charges nothing.
     * @param  string  $currency  Its currency.
     */
    public static function refusal(Money $shown, int $total, string $currency): ?Refusal
    {
        if ($shown->amount === $total && ($total === 0 || $shown->currency === $currency)) {
            return null;
        }
        $charged = new Money($total, $currency);

        return new Refusal(RefusalCode::PriceChanged, 'This costs '.LedgerAmounts::words($charged).'. Check the amount and try again.', "What the call would charge, {$total} {$currency}, is not expectedTotal.", total: $charged);
    }
}
