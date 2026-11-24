<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;

/**
 * The roles the system starts with (docs/design.md PRM-3, question 52's recommendation): ordinary
 * roles, made once at install, which a system admin then changes or retires like any other (PRM-3).
 *
 * The levels are PRM-3's table. Of the permissions that stand apart, the ones the catalogue holds go
 * where PRM-3 puts them: changing roles (the global admin permission) and a plugin's keys to the system
 * admin; suspending a person to the board; exporting personal data to the system admin and the board;
 * resetting a second factor, and merging two records where either has a sign-in, to the system admin;
 * changing another person's sign-in address to the membership and employee roles, and to the system
 * admin for a person who holds a role (MEM-21); revoking another person's phone enrolled for the badge,
 * which goes with unbinding a card, and assigning and unassigning an access card, to the membership
 * role, which binds cards for anyone (ACC-18); recording an identity check, and keeping a person's
 * private photo, to each role that holds members at edit, the system admin, the board, the membership
 * and employee roles, since the two are one step of bringing a member on (MEM-18); reading the identity
 * checks to each role, since each holds members at view; setting how the instructors of a class are paid to
 * the events role and the treasurer (INS-3); deciding a block from registering for missed classes,
 * and excusing a no-show, to the board (EVT-21). The board holds messages at manage, a starting default an
 * admin may change: it answers for the organization's legal texts, its lists and its channels, and an agreement
 * is a document, made and retired as one, so the role that manages agreements writes them whole (CNT-7). The system admin also holds stating a caller's address
 * and the mark of a first-party frontend, passing on sign-ins, which no person uses, so that a system
 * admin can make a frontend's key, and one that signs people in on the frontend's own pages, under the
 * rule that a key never holds more than its maker (PRM-12, API-17, API-13). The system admin carries
 * the global admin permission, which gives every permission whatever the levels
 * ({@see LevelPermissions}, D295), and is stored with every area at manage so that it reads as what it
 * gives. Of the other roles, only the treasurer's reaches money at manage, so only it creates and
 * changes a plan (D175), and the membership role holds certifications at edit, so it grants a
 * certification by hand, since it brings a new member on, from the tour to the grant of the orientation
 * (MEM-22). The instructor's and the shop steward's roles of the table are left out until
 * a holding can carry its limit to the holder's own classes or shop (PRM-5, R59): given without one,
 * either would reach every person.
 */
final class StartingRoles
{
    /** The name of the starting role that holds every power over the system. */
    public const string SYSTEM_ADMIN = 'System admin';

    /** The name of the starting role of the board, which is told of the actions D127 names. */
    public const string BOARD = 'Board member';

    /**
     * The name of the starting role of membership, which is asked to invite a new member to chat (SLK-3),
     * and told what a directory sync could not do (SLK-4).
     */
    public const string MEMBERSHIP = 'Membership';

    /** The name of the starting role that runs events, which is told of a class suggested (EVT-17). */
    public const string EVENTS = 'Events';

    /**
     * The starting roles the system sends notices to, by their starting names: each is never retired, so
     * no change of roles can silence what they are told (R211). Its holdings may all end.
     *
     * @var list<string>
     */
    public const array TOLD = [self::BOARD, self::MEMBERSHIP, self::EVENTS];

    /**
     * The key kept with each starting role when it is made (`roles.starting_key`, R108), by the role's
     * starting name: what finds a starting role whatever an admin has since called it. No operation sets
     * or changes a key, and a role an admin makes has none.
     */
    private const array KEYS = [
        self::SYSTEM_ADMIN => 'systemAdmin',
        self::BOARD => 'boardMember',
        self::MEMBERSHIP => 'membership',
        'Treasurer' => 'treasurer',
        self::EVENTS => 'events',
        'Communications' => 'communications',
        'Employee' => 'frontDesk',
    ];

    /**
     * The key of a starting role, by its starting name.
     *
     * @param  string  $name  The name the table gives it.
     * @return ?string Null for a name that is no starting role's.
     */
    public static function keyOf(string $name): ?string
    {
        return self::KEYS[$name] ?? null;
    }

    /**
     * Every starting role, in the order of PRM-3's table.
     *
     * @return list<RoleDefinition>
     */
    public static function all(): array
    {
        return [
            self::role(self::SYSTEM_ADMIN, 'manage', 'manage', 'manage', 'manage', 'manage', 'manage', 'manage', 'manage', [
                Permission::SystemGlobalAdmin,
                Permission::SystemPluginSettingEdit,
                Permission::ReportsReportRunExportPersonalData,
                Permission::MembersSecondFactorReset,
                Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView,
                Permission::MembersPersonMergeWithSignIn,
                Permission::MembersPersonChangeSignInAddress,
                Permission::SystemCallerAddressState,
                Permission::SystemSignInPass,
                Permission::MembersPrivatePhotoEdit,
                Permission::MembersIdentityCheckCreate,
                Permission::MembersIdentityCheckView,
            ]),
            self::role(self::BOARD, 'manage', 'view', 'view', 'view', 'view', 'manage', 'manage', 'none', [
                Permission::MembersPersonReinstate, Permission::MembersPersonSuspend,
                Permission::ReportsReportRunExportPersonalData,
                Permission::MembersPrivatePhotoEdit,
                Permission::MembersIdentityCheckCreate,
                Permission::MembersIdentityCheckView,
                Permission::EventsEventRegistrationClearNoShowExcuse, Permission::EventsEventRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove, Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd,
            ]),
            self::role(self::MEMBERSHIP, 'manage', 'edit', 'view', 'edit', 'view', 'edit', 'view', 'none', [
                Permission::MembersPersonChangeSignInAddress,
                Permission::AccessBadgeEnrollmentDelete,
                Permission::AccessAccessCardCreate,
                Permission::AccessAccessCardDelete,
                Permission::MembersPrivatePhotoEdit,
                Permission::MembersIdentityCheckCreate,
                Permission::MembersIdentityCheckView,
            ]),
            self::role('Treasurer', 'view', 'manage', 'view', 'none', 'none', 'none', 'view', 'none', [
                Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit,
                Permission::MembersIdentityCheckView,
            ]),
            self::role(self::EVENTS, 'view', 'edit', 'manage', 'view', 'none', 'edit', 'view', 'none', [
                Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit,
                Permission::MembersIdentityCheckView,
            ]),
            self::role('Communications', 'view', 'none', 'view', 'none', 'none', 'manage', 'view', 'none', [
                Permission::MembersIdentityCheckView,
            ]),
            self::role('Employee', 'edit', 'view', 'edit', 'none', 'none', 'none', 'none', 'none', [
                Permission::MembersPersonChangeSignInAddress,
                Permission::MembersPrivatePhotoEdit,
                Permission::MembersIdentityCheckCreate,
                Permission::MembersIdentityCheckView,
            ]),
        ];
    }

    /**
     * The starting role that holds every power over the system.
     *
     * @throws \LogicException When the table has lost it, which a test fails.
     */
    public static function systemAdmin(): RoleDefinition
    {
        foreach (self::all() as $role) {
            if ($role->name === self::SYSTEM_ADMIN) {
                return $role;
            }
        }

        throw new \LogicException('The starting roles hold the system admin.');
    }

    /**
     * One role, its levels in the order of the table's columns.
     *
     * @param  string  $name  The role's name.
     * @param  string  $members  Its level in members.
     * @param  string  $money  In money.
     * @param  string  $events  In events.
     * @param  string  $certifications  In certifications.
     * @param  string  $access  In access.
     * @param  string  $messages  In messages.
     * @param  string  $reports  In reports.
     * @param  string  $system  In system.
     * @param  list<Permission>  $apart  The permissions apart it carries.
     */
    private static function role(string $name, string $members, string $money, string $events, string $certifications, string $access, string $messages, string $reports, string $system, array $apart): RoleDefinition
    {
        $levels = compact('members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system');

        return new RoleDefinition($name, new AreaLevels(array_map(Level::from(...), $levels)), $apart);
    }
}
