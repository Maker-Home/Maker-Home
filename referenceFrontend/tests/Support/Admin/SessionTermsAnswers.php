<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The organization's terms for registering and canceling (EVT-7, EVT-44, EVT-47): the terms in force
 * a session's or a program's answer gives as `effectiveTerms`, from what it states and the settings as they
 * start, registration closing at the start, no switching of pricing level, a full refund until a day before
 * and nothing after, and the materials fee given back less the same fee; and the settings `sessionKeepsMaterialsFee`
 * and `reviewsAsked` as readSetting answers them, which the Session settings page reads.
 */
final class SessionTermsAnswers
{
    /** The setting of keeping the materials fee. */
    public const string KEEPS_FEE = 'sessionKeepsMaterialsFee';

    /** The setting of reviews asked. */
    public const string REVIEWS = 'reviewsAsked';

    /**
     * The terms in force of a record that states the terms given, each the setting's as it starts where it
     * states none, as the answer's `effectiveTerms` gives them.
     *
     * @param  array<string, mixed>  $record  The record's answer, or the fields of it that state terms.
     * @return array<string, mixed>
     */
    public static function inForce(array $record): array
    {
        $seconds = ($record['pricingLevelChangeAllowed'] ?? true) !== false ? $record['pricingLevelChangeSecondsBefore'] ?? null : null;

        return [
            'registrationClosesSecondsBefore' => $record['registrationClosesSecondsBefore'] ?? 0,
            'pricingLevelChangeAllowed' => $seconds !== null,
            'cancelSecondsBefore' => $record['cancelSecondsBefore'] ?? 86400,
            'cancellationFeePercent' => $record['cancellationFeePercent'] ?? 100,
            'keepsMaterialsFee' => $record['keepsMaterialsFee'] ?? false,
            ...($seconds !== null ? ['pricingLevelChangeSecondsBefore' => $seconds] : []),
        ];
    }

    /**
     * The setting of reviews asked as readSetting answers it.
     *
     * @param  bool  $asked  Its value.
     * @return array<string, mixed>
     */
    public static function reviews(bool $asked): array
    {
        return self::yesOrNo(self::REVIEWS, $asked, true);
    }

    /**
     * The setting of keeping the materials fee as readSetting answers it.
     *
     * @param  bool  $keeps  Its value.
     * @return array<string, mixed>
     */
    public static function keepsFee(bool $keeps): array
    {
        return self::yesOrNo(self::KEEPS_FEE, $keeps, false);
    }

    /**
     * A yes-or-no setting as readSetting answers it.
     *
     * @param  string  $key  Its key.
     * @param  bool  $value  Its value.
     * @param  bool  $default  Its default.
     * @return array<string, mixed>
     */
    private static function yesOrNo(string $key, bool $value, bool $default): array
    {
        return ['key' => $key, 'etag' => '"r'.substr(md5($key), 0, 32).'"', 'secret' => false, 'hasValue' => true, 'type' => 'boolean', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $value, 'updatedAt' => A::MOMENT, 'default' => $default];
    }
}
