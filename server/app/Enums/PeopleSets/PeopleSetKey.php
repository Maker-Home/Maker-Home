<?php

declare(strict_types=1);

namespace App\Enums\PeopleSets;

/**
 * The sets of people a record can name (docs/design.md MSG-3, CNT-1, SLK-4): a computed mailing list, a
 * page's audience and an automatic channel each name one, with the record it needs where it needs one.
 * Whether a person is in a set is worked out when asked, and never stored (P6).
 */
enum PeopleSetKey: string
{
    /** Members whose standing is good (MEM-6). */
    case GoodStanding = 'goodStanding';

    /** Members whose standing is good or in grace: everyone who is a member that day (MEM-6). */
    case GoodStandingOrGrace = 'goodStandingOrGrace';

    /** Members on one plan, whose membership on it is in good standing or in grace (MEM-3). */
    case OnPlan = 'onPlan';

    /** The people who hold one role (PRM-4). */
    case RoleHolders = 'roleHolders';

    /**
     * Whether the set names a record, and so is chosen with that record's id: a plan or a role.
     */
    public function namesRecord(): bool
    {
        return match ($this) {
            self::GoodStanding, self::GoodStandingOrGrace => false,
            self::OnPlan, self::RoleHolders => true,
        };
    }

    /**
     * Whether the set only grows: a person in it now is in it from then on, so an automatic channel that
     * follows it adds people and removes nobody (SLK-4, SLK-12). None of these does: each loses people.
     */
    public function onlyGrows(): bool
    {
        return match ($this) {
            self::GoodStanding, self::GoodStandingOrGrace, self::OnPlan, self::RoleHolders => false,
        };
    }

    /**
     * The set in words, for a person refused a record that is for it.
     */
    public function words(): string
    {
        return match ($this) {
            self::GoodStanding => 'members in good standing',
            self::GoodStandingOrGrace => 'members',
            self::OnPlan => 'members on one plan',
            self::RoleHolders => 'the holders of one role',
        };
    }
}
