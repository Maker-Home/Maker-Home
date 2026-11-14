<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the charger (docs/design.md PAY-16, PAY-48): how long a charge may stay sent with no
 * answer recorded before it is settled by reading it at its payment company, how long an order made with
 * the payer there may wait unsent before it is dropped, how long an order the company keeps saying it
 * cannot take now is tried before it fails, how long a charge may stay sent or pending before an admin is
 * alerted to settle it by hand, and how long a method handed over waits for its new company to hold it.
 */
final readonly class PaymentsSettings
{
    /**
     * The seconds after which a charge, or a removal of a method, that was sent and whose answer is not
     * recorded is settled by asking the plugin again: past the guard's limit, so a worker still waiting
     * on the plugin is never overtaken.
     */
    public const string SETTLE_SENDING_AFTER_SECONDS = 'paymentsSettleSendingAfterSeconds';

    /**
     * The seconds an order made with the payer there may wait unsent before it is dropped, so nobody is
     * charged long after they walked away. A renewal's order has no life and is never dropped.
     */
    public const string PAYER_PRESENT_LIFE_SECONDS = 'paymentsPayerPresentLifeSeconds';

    /**
     * The seconds since it was ordered after which a charge the payment company still answers it cannot
     * take now is recorded as failed, to be tried again later, so its origin's recovery takes over.
     */
    public const string ORDERED_GIVE_UP_AFTER_SECONDS = 'paymentsOrderedGiveUpAfterSeconds';

    /**
     * The seconds since it was last sent after which a charge still sent or pending is reported at error
     * on each run of the settling job, for an admin to settle by hand from the company's own records.
     */
    public const string STUCK_AFTER_SECONDS = 'paymentsChargeStuckAfterSeconds';

    /**
     * The seconds a method handed over waits for its new payment company to say it holds the new token
     * before it is given up.
     */
    public const string HAND_OVER_GIVE_UP_AFTER_SECONDS = 'paymentsHandOverGiveUpAfterSeconds';

    /** The default seconds before a charge left in sending is settled: ten minutes. */
    public const int DEFAULT_SETTLE_SENDING_AFTER_SECONDS = 600;

    /** The default seconds an order made with the payer there waits: fifteen minutes. */
    public const int DEFAULT_PAYER_PRESENT_LIFE_SECONDS = 900;

    /** The default seconds an order is tried while the company cannot take it: three days. */
    public const int DEFAULT_ORDERED_GIVE_UP_AFTER_SECONDS = 259200;

    /** The default seconds before a charge sent or pending is reported for an admin: one day. */
    public const int DEFAULT_STUCK_AFTER_SECONDS = 86400;

    /** The default seconds a method handed over waits: fourteen days. */
    public const int DEFAULT_HAND_OVER_GIVE_UP_AFTER_SECONDS = 1209600;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::SETTLE_SENDING_AFTER_SECONDS, SettingType::Integer, self::DEFAULT_SETTLE_SENDING_AFTER_SECONDS),
            new SettingDeclaration(self::PAYER_PRESENT_LIFE_SECONDS, SettingType::Integer, self::DEFAULT_PAYER_PRESENT_LIFE_SECONDS),
            new SettingDeclaration(self::ORDERED_GIVE_UP_AFTER_SECONDS, SettingType::Integer, self::DEFAULT_ORDERED_GIVE_UP_AFTER_SECONDS),
            new SettingDeclaration(self::STUCK_AFTER_SECONDS, SettingType::Integer, self::DEFAULT_STUCK_AFTER_SECONDS),
            new SettingDeclaration(self::HAND_OVER_GIVE_UP_AFTER_SECONDS, SettingType::Integer, self::DEFAULT_HAND_OVER_GIVE_UP_AFTER_SECONDS),
        ];
    }
}
