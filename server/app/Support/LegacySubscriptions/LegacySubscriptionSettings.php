<?php

declare(strict_types=1);

namespace App\Support\LegacySubscriptions;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of legacy subscriptions (docs/design.md PAY-56, PAY-57, PAY-58): whether a payment below
 * the plan's price is honored for the term, whether a payment received sends the payer a receipt, and how
 * many days late a payment that does not come is before it is acted on.
 */
final readonly class LegacySubscriptionSettings
{
    /**
     * Whether an old rate is honored (PAY-57): a payment below the plan's price for its term pays the
     * term in full, the difference waived; otherwise the difference stays owed.
     */
    public const string HONORS_OLD_RATE = 'legacySubscriptionHonorsOldRate';

    /** By default an old rate is honored, as the open question recommends (question 55). */
    public const bool DEFAULT_HONORS_OLD_RATE = true;

    /** Whether a payment received sends the payer this system's receipt (PAY-56); the payment company sends its own. */
    public const string SENDS_RECEIPT = 'legacySubscriptionSendsReceipt';

    /** By default no receipt is sent, since the payment company sends its own. */
    public const bool DEFAULT_SENDS_RECEIPT = false;

    /** How many days past the payment expected a subscription is late, with no word from the payment company (PAY-58). */
    public const string LATE_DAYS = 'legacySubscriptionLateDays';

    /** The default days late. */
    public const int DEFAULT_LATE_DAYS = 7;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::HONORS_OLD_RATE, SettingType::Boolean, self::DEFAULT_HONORS_OLD_RATE),
            new SettingDeclaration(self::SENDS_RECEIPT, SettingType::Boolean, self::DEFAULT_SENDS_RECEIPT),
            new SettingDeclaration(self::LATE_DAYS, SettingType::Integer, self::DEFAULT_LATE_DAYS),
        ];
    }
}
