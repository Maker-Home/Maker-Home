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
     * The day of the newest signature that counts, as a person reads it (`4 Nov 2026`); null where there is
     * none. A voided one is left out.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in the agreement.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function signedOn(PersonAgreement $agreement, \DateTimeZone $zone): ?string
    {
        $counted = array_values(array_filter($agreement->signatures, static fn (AgreementSignature $signature): bool => ! $signature->voided));
        $newest = $counted[0] ?? null;

        return $newest === null ? null : MembershipWords::day($newest->signedAt->setTimezone($zone)->format('Y-m-d'));
    }
}
