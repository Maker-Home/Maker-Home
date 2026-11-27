<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ShadowCharge;
use App\ApiClient\ShadowChargeDifference;
use App\Enums\Tone;
use App\Support\Admin\Words;

/**
 * The words of the Shadow billing page (docs/design.md MIG-15, MIG-40): each difference between what this
 * system would have charged and what the source charged, its badge, and what a row says where they agree
 * or where the source has not yet charged. The old software is "the source" and is never named. A value
 * a newer server sends that this frontend does not know is read as its key in words ({@see Words::of()}).
 */
final class ShadowChargeWords
{
    /**
     * One difference, as its badge and the filter say it.
     *
     * @param  ShadowChargeDifference|string  $difference  The difference.
     */
    public static function difference(ShadowChargeDifference|string $difference): string
    {
        return match ($difference) {
            ShadowChargeDifference::Amount => 'Amount differs',
            ShadowChargeDifference::Tax => 'Tax differs',
            ShadowChargeDifference::Day => 'Charged on another day',
            ShadowChargeDifference::NotCharged => 'Not charged at the source',
            ShadowChargeDifference::NotExpected => 'Not expected here',
            default => Words::of($difference),
        };
    }

    /**
     * The tone of a difference's status: red where one side charged and the other did not, yellow where
     * both charged and differ.
     *
     * @param  ShadowChargeDifference|string  $difference  The difference.
     */
    public static function tone(ShadowChargeDifference|string $difference): Tone
    {
        return match ($difference) {
            ShadowChargeDifference::NotCharged, ShadowChargeDifference::NotExpected => Tone::Danger,
            default => Tone::Warning,
        };
    }

    /**
     * What a row with no difference says: that the two agree where the source charged, and that nothing
     * is known yet where the source has not charged.
     *
     * @param  ShadowCharge  $row  The row.
     */
    public static function noDifference(ShadowCharge $row): string
    {
        return $row->charged === null ? 'None yet' : 'Matches';
    }
}
