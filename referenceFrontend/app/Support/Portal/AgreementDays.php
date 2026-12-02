<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\AgreementSignature;
use App\ApiClient\PersonAgreement;
use App\Support\Admin\MembershipWords;

/**
 * The day a person signed an agreement, as the portal's pages say it (docs/design.md AGR-5): the day of
 * their newest signature, in the organization's time, as `listPersonAgreements` lists it.
 */
final readonly class AgreementDays
{
    /**
     * The day of the newest signature that counts (`counts`), as a person reads a day; null where none
     * counts.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in the agreement.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function signedOn(PersonAgreement $agreement, \DateTimeZone $zone): ?string
    {
        $counted = array_values(array_filter($agreement->signatures, static fn (AgreementSignature $signature): bool => $signature->counts));
        $newest = $counted[0] ?? null;

        return $newest === null ? null : MembershipWords::day($newest->signedAt->setTimezone($zone)->format('Y-m-d'));
    }

    /**
     * The day of the newest signature not voided, whether it counts or not, as a person reads a day: the day an
     * agreement no longer asked of them was signed; null where none is on record.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in the agreement.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function lastSignedOn(PersonAgreement $agreement, \DateTimeZone $zone): ?string
    {
        $kept = array_values(array_filter($agreement->signatures, static fn (AgreementSignature $signature): bool => ! $signature->voided));
        $newest = $kept[0] ?? null;

        return $newest === null ? null : MembershipWords::day($newest->signedAt->setTimezone($zone)->format('Y-m-d'));
    }
}
