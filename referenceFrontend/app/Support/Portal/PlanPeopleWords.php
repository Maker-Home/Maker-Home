<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Membership;
use App\ApiClient\MembershipInvitation;
use App\ApiClient\MembershipInvitationState;
use App\ApiClient\MembershipPerson;
use App\ApiClient\MembershipPersonState;

/**
 * The words of a plan's other people (MEM-2, ACC-18), for the member's Billing page and
 * the admin's membership page, read from what the API answers: the count of places taken, each person's age
 * group and status, each invitation's status, and the age groups a person is added in, from the organization's
 * age groups as set. A group runs from the age it starts at to the year before the next one starts; one that
 * ends by 18 adds a child.
 */
final class PlanPeopleWords
{
    /** The age a child's age group ends by. */
    private const int ADULT_AGE = 18;

    /**
     * "People on this plan (2 of 4)": the payer, each other person and each invitation that waits, of what the
     * plan covers.
     *
     * @param  Membership  $membership  The membership as read, with its people.
     * @param  list<MembershipInvitation>  $invitations  Every invitation of its plan.
     * @param  int  $covers  How many people its plan covers.
     */
    public static function heading(Membership $membership, array $invitations, int $covers): string
    {
        return 'People on this plan ('.self::taken($membership, $invitations).' of '.$covers.')';
    }

    /**
     * How many places are taken: the payer, each other person, and each invitation that waits.
     *
     * @param  Membership  $membership  The membership as read.
     * @param  list<MembershipInvitation>  $invitations  Every invitation of its plan.
     */
    public static function taken(Membership $membership, array $invitations): int
    {
        $waiting = array_filter($invitations, static fn (MembershipInvitation $invitation): bool => $invitation->state === MembershipInvitationState::Pending);

        return 1 + count($membership->people ?? []) + count($waiting);
    }

    /**
     * The age groups, each by the age it starts at, in words: "Under 16", "16 to 17", "18 and over".
     *
     * @param  list<int>  $bands  The age each group starts at, youngest first.
     * @return array<int, string>
     */
    public static function groups(array $bands): array
    {
        $groups = [];
        foreach ($bands as $index => $from) {
            $next = $bands[$index + 1] ?? null;
            $groups[$from] = match (true) {
                $next === null => $from.' and over',
                $from === 0 => 'Under '.$next,
                $next - 1 === $from => (string) $from,
                default => $from.' to '.($next - 1),
            };
        }

        return $groups;
    }

    /**
     * One age group in words; empty for none, and the age it starts at for a group not among those set.
     *
     * @param  ?int  $from  The age the group starts at.
     * @param  list<int>  $bands  The age each group starts at.
     */
    public static function group(?int $from, array $bands): string
    {
        if ($from === null) {
            return '';
        }

        return self::groups($bands)[$from] ?? 'From '.$from;
    }

    /**
     * Whether an age group adds a child: one that ends by 18.
     *
     * @param  ?int  $from  The age the group starts at.
     * @param  list<int>  $bands  The age each group starts at.
     */
    public static function isChild(?int $from, array $bands): bool
    {
        if ($from === null) {
            return false;
        }
        $index = array_search($from, $bands, true);
        if ($index === false) {
            return $from < self::ADULT_AGE;
        }
        $next = $bands[$index + 1] ?? null;

        return $next !== null && $next <= self::ADULT_AGE;
    }

    /**
     * A person's status.
     *
     * @param  MembershipPerson  $person  The person on the plan.
     */
    public static function personStatus(MembershipPerson $person): string
    {
        return match ($person->state) {
            MembershipPersonState::Added => 'Added',
            MembershipPersonState::LinkSent => 'Link sent',
            MembershipPersonState::SignedIn => 'Signed in',
            default => 'Added',
        };
    }

    /**
     * Whether a person may be sent the link to set up their sign-in again: one who has not signed in.
     *
     * @param  MembershipPerson  $person  The person on the plan.
     */
    public static function maySendAgain(MembershipPerson $person): bool
    {
        return $person->state !== MembershipPersonState::SignedIn;
    }

    /**
     * An invitation's status.
     */
    public static function invitationStatus(MembershipInvitation $invitation): string
    {
        return match ($invitation->state) {
            MembershipInvitationState::Declined => 'Declined',
            MembershipInvitationState::Expired => 'Expired',
            default => 'Invited',
        };
    }

    /**
     * What a child who has not signed in does meanwhile.
     *
     * @param  bool  $own  Whether the payer reads it, or an admin.
     */
    public static function comesIn(bool $own): string
    {
        return $own ? 'Comes in with you until they set up their own sign-in.' : 'Comes in with the person who pays until they set up their own sign-in.';
    }
}
