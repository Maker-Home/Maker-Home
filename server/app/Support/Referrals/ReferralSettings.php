<?php

declare(strict_types=1);

namespace App\Support\Referrals;

use App\Enums\Referrals\ReferralRewardType;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings of referrals (docs/design.md REF-1 to REF-4): whether they are offered, which reward a
 * referral gives and how much, how long the new member stays before it qualifies, who counts as new,
 * whether people of one household may refer each other, and whether the referring member is told of a reward.
 * Referrals and the notice start off.
 */
final readonly class ReferralSettings
{
    /** Whether referrals are offered: a code is made and a join records a referral only while it is true. */
    public const string ON = 'referralsOn';

    /** The type of reward a referral gives: a value of {@see ReferralRewardType}. */
    public const string REWARD = 'referralReward';

    /** How many free months a referral gives, where the reward is free months. */
    public const string FREE_MONTHS = 'referralFreeMonths';

    /** How much credit a referral gives, in minor units of the organization's currency, where the reward is credit. */
    public const string CREDIT_AMOUNT = 'referralCreditAmount';

    /** How many paid months in a row a monthly membership is paid before its referral qualifies. */
    public const string MONTHS_IN_ROW = 'referralMonthsInRow';

    /** How many days the first payment of an annual membership stands unrefunded before its referral qualifies. */
    public const string ANNUAL_DAYS = 'referralAnnualDays';

    /**
     * Who counts as new: 0 for only a person no membership ever covered; a number of days for also one
     * whose last membership ended at least that many days before.
     */
    public const string NEW_AFTER_DAYS = 'referralNewAfterDays';

    /** Whether a person of the referring member's household, or covered by a membership that covers them, may be referred. */
    public const string WITHIN_HOUSEHOLD = 'referralsWithinHousehold';

    /**
     * Whether the referring member is told when a referral gives them its reward. It starts off, since the
     * system sends it by itself.
     */
    public const string REWARD_NOTICES_ENABLED = 'referralRewardNoticesEnabled';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::ON, SettingType::Boolean, false),
            new SettingDeclaration(self::REWARD, SettingType::Text, ReferralRewardType::FreeMonths->value),
            new SettingDeclaration(self::FREE_MONTHS, SettingType::Integer, 1),
            new SettingDeclaration(self::CREDIT_AMOUNT, SettingType::Integer, 2500),
            new SettingDeclaration(self::MONTHS_IN_ROW, SettingType::Integer, 3),
            new SettingDeclaration(self::ANNUAL_DAYS, SettingType::Integer, 30),
            new SettingDeclaration(self::NEW_AFTER_DAYS, SettingType::Integer, 0),
            new SettingDeclaration(self::WITHIN_HOUSEHOLD, SettingType::Boolean, false),
            new SettingDeclaration(self::REWARD_NOTICES_ENABLED, SettingType::Boolean, false),
        ];
    }

    /**
     * The check of each setting that has one beyond its type, by the setting's name.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        $rewards = array_map(static fn (ReferralRewardType $type): string => $type->value, ReferralRewardType::cases());

        return [
            self::REWARD => static fn (string|int|bool|array $value): ?string => is_string($value) && in_array($value, $rewards, true) ? null : 'This setting is one of: '.implode(', ', $rewards).'.',
            self::FREE_MONTHS => SettingChecks::between(1, 12),
            self::CREDIT_AMOUNT => SettingChecks::between(1, 100_000),
            self::MONTHS_IN_ROW => SettingChecks::between(1, 24),
            self::ANNUAL_DAYS => SettingChecks::between(1, 365),
            self::NEW_AFTER_DAYS => SettingChecks::atLeast(0),
        ];
    }
}
