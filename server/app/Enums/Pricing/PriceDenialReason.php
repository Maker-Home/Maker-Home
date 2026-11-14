<?php

declare(strict_types=1);

namespace App\Enums\Pricing;

use App\Enums\Catalogue\RefusalCode;

/**
 * Why a price rule or a tax rule denied a line's price (docs/design.md INT-10): a denial carries one, so
 * the price quote answers a code a rule refused apart from a rule that failed without comparing words.
 * {@see self::RuleFailed} is given only by the one caller of the rules, for a rule that threw; a rule's
 * own denial gives one of the others.
 */
enum PriceDenialReason: string
{
    /** The rule threw, so it could not work the price out. Given only by the rules' caller. */
    case RuleFailed = 'ruleFailed';

    /** The rule cannot price the line now: no rate or price of it is in force on the day. */
    case NotPriced = 'notPriced';

    /** The discount code given is unknown, used up, ended or not for this payer (PAY-17). */
    case CodeRefused = 'codeRefused';

    /** The line is in a currency the rule does not price. */
    case CurrencyRefused = 'currencyRefused';

    /**
     * The refusal the price quote answers for a denial of this reason.
     */
    public function refusalCode(): RefusalCode
    {
        return match ($this) {
            self::RuleFailed,
            self::NotPriced => RefusalCode::PriceUnavailable,
            self::CodeRefused => RefusalCode::CodeRefused,
            self::CurrencyRefused => RefusalCode::CurrencyRefused,
        };
    }
}
