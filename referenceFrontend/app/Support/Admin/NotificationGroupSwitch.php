<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Notification;
use App\ApiClient\NotificationGroup;
use App\Support\Portal\NoticeWords;

/**
 * One group of notifications as the catalogue draws it (docs/design.md NTF-1, MIG-42): its words, and how
 * many of its notifications that have a switch are on for the whole organization, as the list of the group
 * read them, or null where the read was refused. A notification is off until an admin turns it on, and a
 * group is a shortcut that turns every notification in it at once. Here too the words of one notification's
 * state, on the catalogue and on its own page.
 */
final readonly class NotificationGroupSwitch
{
    /** What a group says where none of its notifications is on. */
    public const string OFF_LINE = 'Off: nothing in this group is sent to anyone.';

    /** What a notification that is on says. */
    public const string ON = 'On';

    /** What a notification that is off says on the catalogue. */
    public const string OFF = 'Off';

    /** What a notification that is always enabled says on the catalogue. */
    public const string ALWAYS_ON = 'Always on';

    /** What a notification that is off says on its own page. */
    public const string OFF_PAGE_LINE = 'Off: not sent to anyone.';

    /** What a notification that is always enabled says on its own page. */
    public const string ALWAYS_PAGE_LINE = 'Always sent.';

    /** The groups in the order the catalogue draws them. */
    public const array ORDER = [NotificationGroup::BillingAndAccount, NotificationGroup::ClassesAndEvents, NotificationGroup::Security, NotificationGroup::Roles];

    /**
     * @param  NotificationGroup  $group  The group.
     * @param  ?int  $on  How many of its notifications that have a switch are on; null where it was not read.
     * @param  ?int  $switched  How many of its notifications have a switch; null where it was not read.
     */
    public function __construct(
        public NotificationGroup $group,
        public ?int $on,
        public ?int $switched,
    ) {}

    /**
     * A group as the list of its notifications reads: each one that is not always enabled counted, and
     * counted on where it is enabled.
     *
     * @param  NotificationGroup  $group  The group.
     * @param  ?list<Notification>  $notifications  Its notifications; null where the read was refused.
     */
    public static function of(NotificationGroup $group, ?array $notifications): self
    {
        if ($notifications === null) {
            return new self($group, null, null);
        }
        $switched = array_values(array_filter($notifications, static fn (Notification $notification): bool => $notification->alwaysEnabled !== true));

        return new self($group, count(array_filter($switched, static fn (Notification $notification): bool => $notification->enabled)), count($switched));
    }

    /**
     * A group's name as an admin reads it: the portal's words ({@see NoticeWords::groupTitle()}), but for the
     * group of a role's notices, which the portal calls the person's own and an admin reads as "Roles".
     *
     * @param  NotificationGroup  $group  The group.
     */
    public static function title(NotificationGroup $group): string
    {
        return $group === NotificationGroup::Roles ? 'Roles' : NoticeWords::groupTitle($group);
    }

    /**
     * What the catalogue says of a notification's group: its group's name, and None for a post to a
     * destination, which is in no group.
     *
     * @param  NotificationGroup|string|null  $group  The notification's group as the server answers it.
     */
    public static function groupName(NotificationGroup|string|null $group): string
    {
        return $group instanceof NotificationGroup ? self::title($group) : ($group ?? 'None');
    }

    /**
     * What the catalogue says of a notification's state: On, Off, or Always on for one that is always enabled.
     *
     * @param  Notification  $notification  The notification.
     */
    public static function statusOf(Notification $notification): string
    {
        return match (true) {
            $notification->alwaysEnabled === true => self::ALWAYS_ON,
            $notification->enabled => self::ON,
            default => self::OFF,
        };
    }

    /**
     * What the group's state says: On where every notification of it that has a switch is on, the off line
     * where none is, and "N of M on" otherwise; null where it was not read.
     */
    public function status(): ?string
    {
        return match (true) {
            $this->on === null || $this->switched === null => null,
            $this->on === $this->switched => self::ON,
            $this->on === 0 => self::OFF_LINE,
            default => "{$this->on} of {$this->switched} on",
        };
    }

    /**
     * Whether Enable all has something to turn on: some notification of it is off.
     */
    public function anyOff(): bool
    {
        return $this->on !== null && $this->on < $this->switched;
    }

    /**
     * Whether Disable all has something to turn off: some notification of it is on.
     */
    public function anyOn(): bool
    {
        return $this->on !== null && $this->on > 0;
    }
}
