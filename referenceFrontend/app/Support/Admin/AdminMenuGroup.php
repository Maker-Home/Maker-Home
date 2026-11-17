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
    case BillingSwitch = 'billingSwitch';
    case Events = 'events';
    case Courses = 'courses';
    case Access = 'access';
    case MessagesAndPages = 'messagesAndPages';
    case ReportsAndRecords = 'reportsAndRecords';
    case SetUp = 'setUp';
    case Connections = 'connections';
    case System = 'system';
    case More = 'more';

    /**
     * The group's heading in the menu, in the project's words; none for the entries that stand alone.
     */
    public function label(): ?string
    {
        return match ($this) {
            self::Alone => null,
            self::People => 'People',
            self::Money => 'Money',
            self::Billing => 'Billing',
            self::BillingSwitch => 'Billing switch',
            self::Events => 'Events',
            self::Courses => 'Courses',
            self::Access => 'Access',
            self::MessagesAndPages => 'Messages and pages',
            self::ReportsAndRecords => 'Reports and records',
            self::SetUp => 'Set up',
            self::Connections => 'Connections',
            self::System => 'System',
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
     * Whether the group is open when the page shown is in no group the person is shown, as on the admin
     * home: People, which holds what most admins come for. Every other group then stays closed.
     */
    public function opensByDefault(): bool
    {
        return $this === self::People;
    }
}
