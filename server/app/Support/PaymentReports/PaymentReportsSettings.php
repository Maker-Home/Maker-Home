<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of refunds (docs/design.md PAY-10, SEC-59, D217): how long an order to give money back can
 * still be confirmed, and which payment plugin gives back a payment that each import source brought. A
 * refund sent and not answered is left alone, and reported for an admin, by the payments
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
     * The payment plugin whose payment company took the card payments that each import source brought,
     * kept by the source's name, `{"<source's name>": "<payment plugin's id>"}`. A payment the import
     * brought that carries the company's own id for its charge is given back through the plugin named for
     * its source, where that plugin is installed and declares that it refunds a charge made elsewhere; one
     * of a source the map does not name is refunded where it was made. Empty until someone fills it.
     */
    public const string IMPORTED_PAYMENTS_PLUGIN = 'paymentReportsImportedPaymentsPlugin';

    /**
     * The declarations: the map is an object by source name, empty or not, so it is changed in place by
     * a patch (OPS-16).
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::REFUND_ORDER_DAYS, SettingType::Integer, self::DEFAULT_REFUND_ORDER_DAYS),
            new SettingDeclaration(self::IMPORTED_PAYMENTS_PLUGIN, SettingType::Structured, [], keyed: true),
        ];
    }
}
