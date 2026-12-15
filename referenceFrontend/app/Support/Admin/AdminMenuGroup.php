<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * The groups of the admin menu (docs/design.md ADM-22). An entry says its group in its own service provider
 * ({@see AdminMenuEntry::in()}), and whether the group marks it ({@see AdminMenuEntry::marked()}). The home
 * page stands alone above every group, with no heading. The groups stand in alphabetical order by their
 * heading as drawn, whatever order the cases are declared in, except Developer, which is last and grey
 * (ADM-20), and More, which follows it: an entry that names no group falls under More, so a part that has
 * not yet learned of groups loses nothing. The groups of the parts still to come are here already, so each
 * finds its place without moving another: a group with no entry is not drawn.
 */
enum AdminMenuGroup: string
{
    case Alone = 'alone';
    case People = 'people';
    case Money = 'money';
    case Billing = 'billing';
    case Programs = 'programs';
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
            self::Programs => 'Programs',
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
     * Where the group stands in the menu: lower first. The entries that stand alone come first; then the
     * groups by their heading, in alphabetical order as a person reads it ({@see strcasecmp()}); then the
     * secondary groups below the rule, the two settings groups in that order and Developer last; then More.
     */
    public function order(): int
    {
        $headed = array_values(array_filter(
            self::cases(),
            static fn (self $group): bool => ! in_array($group, [self::Alone, self::More], true) && ! $group->isSecondary(),
        ));
        usort($headed, static fn (self $first, self $second): int => strcasecmp((string) $first->label(), (string) $second->label()));
        $order = array_search($this, [self::Alone, ...$headed, self::SetUp, self::System, self::Developer, self::More], true);
        if (! is_int($order)) {
            throw new \LogicException('A group of the admin menu is not among its cases.');
        }

        return $order;
    }

    /**
     * Whether the group is drawn as a secondary part of the menu: grey, at its foot, set apart by a rule
     * (docs/design.md ADM-20, ADM-22): the two settings groups, which are set once and seldom opened, and
     * Developer, what a person writing against the API reads.
     */
    public function isSecondary(): bool
    {
        return in_array($this, [self::SetUp, self::System, self::Developer], true);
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
