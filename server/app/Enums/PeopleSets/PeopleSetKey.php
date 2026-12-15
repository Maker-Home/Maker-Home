<?php

declare(strict_types=1);

namespace App\Enums\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetOfDocument;
use App\Support\PeopleSets\PeopleSets;

/**
 * The sets of people a record can name (docs/design.md MSG-3, CNT-1, SLK-4): a computed mailing list, a
 * page's audience and a directory sync each name one, with the record it needs where it needs one.
 * Whether a person is in a set is worked out when asked, and never stored (P6).
 */
enum PeopleSetKey: string
{
    /** Members whose standing is good (MEM-6). */
    case GoodStanding = 'goodStanding';

    /** Members whose standing is good or in grace: everyone who is a member that day (MEM-6). */
    case GoodStandingOrGrace = 'goodStandingOrGrace';

    /**
     * The members as events and classes count them (EVT-1, MEM-24): in good standing or in grace, or pending
     * only because their paid first term waits for a program. Sessions alone follow it, so no record names it
     * ({@see sessionsAlone()}).
     */
    case SessionMembers = 'sessionMembers';

    /** Members on one plan, whose membership on it is in good standing or in grace (MEM-3). */
    case OnPlan = 'onPlan';

    /** The people who hold one role (PRM-4). */
    case RoleHolders = 'roleHolders';

    /** The people whose holding of one certification is current or due for renewal (CERT-6). As a document's audience, the people whose holding is current, due for renewal, or expired and still renewable (CNT-7). */
    case CertificationHolders = 'certificationHolders';

    /** The people with a confirmed registration for one session, not canceled (EVT-3). */
    case SessionRegistrants = 'sessionRegistrants';

    /** The people on the list of instructors of any program in use (CERT-11). */
    case Instructors = 'instructors';

    /** The people who completed a session of one program: their completion took effect, and its mark stands (EVT-10, SLK-12). */
    case CompletedProgram = 'completedProgram';

    /**
     * The people registered for a session of a program the document goes with, the session's instructors and the
     * guardians of a registrant under 18 (CNT-1). It names no record: it follows the programs of the document it
     * is the audience of, so it is a document's alone ({@see readsWithDocument()}).
     */
    case ProgramRegistrants = 'programRegistrants';

    /**
     * The type of record the set is chosen with, by that record's id; null for a set chosen with none.
     */
    public function recordType(): ?PeopleSetRecordType
    {
        return match ($this) {
            self::GoodStanding, self::GoodStandingOrGrace, self::SessionMembers, self::Instructors, self::ProgramRegistrants => null,
            self::OnPlan => PeopleSetRecordType::Plan,
            self::RoleHolders => PeopleSetRecordType::Role,
            self::CertificationHolders => PeopleSetRecordType::Certification,
            self::SessionRegistrants => PeopleSetRecordType::Event,
            self::CompletedProgram => PeopleSetRecordType::Program,
        };
    }

    /**
     * Whether the set names a record, and so is chosen with that record's id.
     */
    public function namesRecord(): bool
    {
        return $this->recordType() !== null;
    }

    /**
     * Whether the set only grows by its key, before the record it names is asked, so that a directory sync
     * that follows it adds people and removes nobody (SLK-4, SLK-12). Only the people who completed a program
     * do: a person leaves it only where an admin clears their mark of completion, which no channel acts on,
     * unless the program grants a certification that removes people from its channel; the registry asks the
     * set for that ({@see PeopleSets::isGrowOnly()}). Each of the others loses people.
     */
    public function isGrowOnly(): bool
    {
        return match ($this) {
            self::GoodStanding, self::GoodStandingOrGrace, self::SessionMembers, self::OnPlan, self::RoleHolders, self::CertificationHolders, self::SessionRegistrants, self::Instructors, self::ProgramRegistrants => false,
            self::CompletedProgram => true,
        };
    }

    /**
     * The set in words, for a person refused a record that is for it.
     */
    public function words(): string
    {
        return match ($this) {
            self::GoodStanding => 'members in good standing',
            self::GoodStandingOrGrace, self::SessionMembers => 'members',
            self::OnPlan => 'members on one plan',
            self::RoleHolders => 'the holders of one role',
            self::CertificationHolders => 'the holders of one certification',
            self::SessionRegistrants => 'the people registered for one event',
            self::Instructors => 'instructors',
            self::CompletedProgram => 'the people who completed one program',
            self::ProgramRegistrants => 'the people registered for a class of its program',
        };
    }

    /**
     * Whether the set is read with the document it is the audience of, which says who is in it, and so is a
     * document's alone: no mailing list, channel or other record follows it, and a read of it with no document
     * holds nobody. Its part answers it as a set of a document ({@see PeopleSetOfDocument}).
     */
    public function readsWithDocument(): bool
    {
        return $this === self::ProgramRegistrants;
    }

    /**
     * The sets a document's audience alone may be, which a mailing list and a channel refuse.
     *
     * @return list<self>
     */
    public static function documentsAlone(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $key): bool => $key->readsWithDocument()));
    }

    /**
     * The sets events alone follow, which no mailing list, channel or document names: the members as events
     * count them (EVT-1, MEM-24).
     *
     * @return list<self>
     */
    public static function sessionsAlone(): array
    {
        return [self::SessionMembers];
    }
}
