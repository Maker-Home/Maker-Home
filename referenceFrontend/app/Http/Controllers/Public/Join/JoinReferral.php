<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\Services\Admin\OrganizationTime;
use Illuminate\Http\Request;

/**
 * The referral code a join carries (docs/design.md REF-1): from a member's link (`/join?referral=CODE`),
 * kept on each plan's link to the details step, where the field "Referral code (optional)" holds it and it
 * may be typed by hand or changed. It is sent as `referralCode` of `startMembershipPurchase` where it is not
 * empty. Nothing here checks it: no page says whether a code is known or whose it is, and the join never
 * waits on it. While the organization does not offer referrals (`referralsOn`, as readOrganization answers
 * it) the field is not drawn and a code is dropped. A code longer than the server takes is dropped too, so a
 * join is never refused for it.
 */
final readonly class JoinReferral
{
    /** The field of the address that carries the code to the plans and to the details step. */
    public const string QUERY = 'referral';

    /** The form's field, as startMembershipPurchase names it. */
    public const string FIELD = 'referralCode';

    /** The longest code the server takes as typed. */
    public const int MAX_LENGTH = 20;

    /**
     * Whether the organization offers referrals now, as readOrganization answers it; false where it cannot be read.
     *
     * @param  OrganizationTime  $organization  The organization, read once a request.
     */
    public static function offered(OrganizationTime $organization): bool
    {
        return $organization->organization()?->referralsOn === true;
    }

    /**
     * The code the page's address carries, while referrals are offered.
     *
     * @param  Request  $request  The page's request.
     * @param  OrganizationTime  $organization  The organization, read once a request.
     * @return ?string The code, trimmed; null for none, for one too long, or while referrals are not offered.
     */
    public static function fromAddress(Request $request, OrganizationTime $organization): ?string
    {
        $value = $request->query->all()[self::QUERY] ?? null;

        return self::offered($organization) ? self::usable(is_string($value) ? $value : null) : null;
    }

    /**
     * The code the form sent, while referrals are offered.
     *
     * @param  Request  $request  The form.
     * @param  OrganizationTime  $organization  The organization, read once a request.
     * @return ?string The code, trimmed; null for none, for one too long, or while referrals are not offered.
     */
    public static function fromForm(Request $request, OrganizationTime $organization): ?string
    {
        $value = $request->input(self::FIELD);

        return self::offered($organization) ? self::usable(is_string($value) ? $value : null) : null;
    }

    /**
     * A plan's address, carrying the code where there is one.
     *
     * @param  string  $planId  The plan.
     * @param  ?string  $code  The code; null for none.
     * @return array<string, string> The route's parameters.
     */
    public static function planParameters(string $planId, ?string $code): array
    {
        return $code === null ? ['planId' => $planId] : ['planId' => $planId, self::QUERY => $code];
    }

    /**
     * A code as it may be sent: trimmed, not empty and no longer than the server takes.
     *
     * @param  ?string  $value  What the address or the form gave; null where it gave no text.
     */
    private static function usable(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $code = trim($value);

        return $code === '' || mb_strlen($code) > self::MAX_LENGTH ? null : $code;
    }
}
