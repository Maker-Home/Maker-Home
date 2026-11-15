<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of refunds (docs/design.md PAY-10, SEC-59): how long an order to give money back can still
 * be confirmed. A refund sent and not answered is left alone, and reported for an admin, by the payments
 * part's own settings for a charge, so the two are settled alike.
 */
final readonly class PaymentReportsSettings
{
    /**
     * The days an order to give money back can be confirmed in, counted from when it was ordered. An older
     * order has lapsed: it is never confirmed, and the refund is ordered again, against what is left of
     * the payment then.
     */
    public const string REFUND_ORDER_DAYS = 'paymentReportsRefundOrderDays';

    /** The default days an order to give money back can be confirmed in. */
    public const int DEFAULT_REFUND_ORDER_DAYS = 7;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::REFUND_ORDER_DAYS, SettingType::Integer, self::DEFAULT_REFUND_ORDER_DAYS),
        ];
    }
}
