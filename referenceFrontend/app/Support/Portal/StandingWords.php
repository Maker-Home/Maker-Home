<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Membership;
use App\ApiClient\Standing;
use App\Support\Admin\MembershipWords;

/**
 * A member's standing in plain words, as the portal tells it (docs/design.md POR-6, MEM-6). Which
 * membership is told is the newest that has not ended, since the API lists a person's memberships, those
 * of their household among them, the newest first; with none that stands, the newest that ended. The
 * standing itself is the API's, derived there and never here.
 */
final class StandingWords
{
    /** What is said of a person with no membership at all. */
    public const string NONE = 'You have no membership.';

    /** What is said of a person whose memberships have all ended. */
    public const string ENDED = 'Your membership has ended.';

    /**
     * The membership the portal tells the standing of.
     *
     * @param  list<Membership>  $memberships  The person's memberships, the newest first, as the API lists them.
     * @return ?Membership Null when the person has none.
     */
    public static function told(array $memberships): ?Membership
    {
        foreach ($memberships as $membership) {
            if ($membership->standing !== Standing::Ended) {
                return $membership;
            }
        }

        return $memberships[0] ?? null;
    }

    /**
     * The sentence for a membership's standing.
     *
     * @param  ?Membership  $membership  The membership told; null for none.
     */
    public static function sentence(?Membership $membership): string
    {
        if ($membership === null) {
            return self::NONE;
        }

        if ($membership->standing === Standing::Pending && MembershipChoices::firstTermWaits($membership)) {
            // Pending until the first term starts, a member for classes and events meanwhile (MEM-24).
            return MembershipWords::firstTermStarts($membership);
        }

        return match ($membership->standing) {
            Standing::Good => 'Your membership is in good standing.',
            Standing::Grace => 'A payment is late. Your membership is in its grace period and still counts until the grace period ends.',
            Standing::Pending => 'Your membership has not started yet.',
            Standing::Lapsed => 'Your membership has lapsed: it is no longer paid for.',
            Standing::Suspended => 'Your membership is suspended.',
            Standing::Ended => self::ENDED,
            default => 'Your membership stands as the member system says: '.$membership->standing.'.',
        };
    }
}
