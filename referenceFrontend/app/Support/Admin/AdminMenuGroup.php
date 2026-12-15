<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * The groups of the admin menu, in the order the menu shows them. An entry says its group in its own
 * service provider ({@see AdminMenuEntry::in()}); inside a group the entries stand by position. The home
 * page stands alone above every group, with no heading; an entry that names no group falls under More,
 * last, so a part that has not yet learned of groups loses nothing. The groups of the parts still to come
 * are here already, so each finds its place without moving another: a group with no entry is not drawn.
 */
enum AdminMenuGroup: string
{
    case Alone = 'alone';
    case People = 'people';
    case Money = 'money';
    case Billing = 'billing';
    case ProgramsAndSessions = 'programsAndSessions';
    case Access = 'access';
    case Communications = 'communications';
    case ReportsAndRecords = 'reportsAndRecords';
    case SetUp = 'setUp';
    case System = 'system';
    case Developer = 'developer';
    case More = 'more';

    /**
     * The group's heading in the menu, in the project's words; none for the entries that stand alone.
     */
    public function label(): ?string
    {
        return match ($this) {
            self::Alone => null,
            self::People => 'People',
            self::Money => 'Financials',
            self::Billing => 'Billing',
            self::ProgramsAndSessions => 'Programs and sessions',
            self::Access => 'Access',
            self::Communications => 'Communications',
            self::ReportsAndRecords => 'Reports',
            self::SetUp => 'Ops Settings',
            self::System => 'Sys Settings',
            self::Developer => 'Developer',
            self::More => 'More',
        };
    }

    /**
     * Where the group stands in the menu: lower first. It is the order the cases are declared in.
     */
    public function order(): int
    {
        $order = array_search($this, self::cases(), true);
        if (! is_int($order)) {
            throw new \LogicException('A group of the admin menu is not among its cases.');
        }

        return $order;
    }

    /**
     * Whether the group is drawn as a secondary part of the menu: grey, at its foot, set apart by a rule
     * (docs/design.md ADM-20). Developer is, as what a person writing against the API reads.
     */
    public function isSecondary(): bool
    {
        return $this === self::Developer;
    }

    /**
     * Whether the group is open when the page shown is in no group the person is shown, as on the admin
     * home: People, which holds what most admins come for. Every other group then stays closed.
     */
    public function opensByDefault(): bool
    {
        return $this === self::People;
    }
}
