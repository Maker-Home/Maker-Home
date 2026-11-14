<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the charger (docs/design.md PAY-16): how long a charge may stay sent with no answer
 * recorded before it is settled by reading it at its payment company, and how long an order made with the payer
 * there may wait unsent before it is dropped.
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

    /** The default seconds before a charge left in sending is settled: ten minutes. */
    public const int DEFAULT_SETTLE_SENDING_AFTER_SECONDS = 600;

    /** The default seconds an order made with the payer there waits: fifteen minutes. */
    public const int DEFAULT_PAYER_PRESENT_LIFE_SECONDS = 900;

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
        ];
    }
}
