<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the ledger (docs/design.md PAY-41): how long an order to pay credit out can still be
 * confirmed.
 */
final readonly class LedgerSettings
{
    /**
     * The days an order to pay credit out can be confirmed in, counted from when it was ordered. An older
     * order has lapsed: it is never confirmed, and the payout is ordered again, against the credit the
     * payer has then.
     */
    public const string PAYOUT_ORDER_DAYS = 'creditPayoutOrderDays';

    /** The default days an order to pay credit out can be confirmed in. */
    public const int DEFAULT_PAYOUT_ORDER_DAYS = 30;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PAYOUT_ORDER_DAYS, SettingType::Integer, self::DEFAULT_PAYOUT_ORDER_DAYS),
        ];
    }
}
