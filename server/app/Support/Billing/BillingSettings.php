<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The billing schedule's settings (docs/design.md PAY-6, PAY-20, PAY-33): the hour of the organization's
 * day from which what falls due is charged, and how many days ahead a yearly renewal and a card that runs
 * out before a renewal are told.
 */
final readonly class BillingSettings
{
    /** The hour of the organization's day, 0 to 23, from which the accounts due that day are charged. */
    public const string CHARGE_FROM_HOUR = 'billingChargeFromHour';

    /** How many days before a yearly membership renews its payer is told what it will charge (PAY-20). */
    public const string YEARLY_RENEWAL_NOTICE_DAYS = 'billingYearlyRenewalNoticeDays';

    /** How many days before a renewal its payer is told that their saved card runs out before it (PAY-20). */
    public const string CARD_EXPIRY_NOTICE_DAYS = 'billingCardExpiryNoticeDays';

    /** The default hour: nine in the morning. */
    public const int DEFAULT_CHARGE_FROM_HOUR = 9;

    /** The default days before a yearly renewal: fourteen. */
    public const int DEFAULT_YEARLY_RENEWAL_NOTICE_DAYS = 14;

    /** The default days before a renewal that a card running out is told: fourteen. */
    public const int DEFAULT_CARD_EXPIRY_NOTICE_DAYS = 14;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::CHARGE_FROM_HOUR, SettingType::Integer, self::DEFAULT_CHARGE_FROM_HOUR),
            new SettingDeclaration(self::YEARLY_RENEWAL_NOTICE_DAYS, SettingType::Integer, self::DEFAULT_YEARLY_RENEWAL_NOTICE_DAYS),
            new SettingDeclaration(self::CARD_EXPIRY_NOTICE_DAYS, SettingType::Integer, self::DEFAULT_CARD_EXPIRY_NOTICE_DAYS),
        ];
    }
}
