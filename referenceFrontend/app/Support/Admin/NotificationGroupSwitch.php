<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\NotificationGroup;
use App\ApiClient\Setting;

/**
 * One group of notifications as the catalogue draws it (docs/design.md NTF-1, MIG-42): its words, and its
 * switch for the whole organization, the setting `notificationsOn` followed by the group's name, as it was
 * read, or null where the person may not read it or the read was refused. A group is off until an admin
 * turns it on, and a setting nobody set reads as its default, off.
 */
final readonly class NotificationGroupSwitch
{
    /** What a group that is off says, on the catalogue and on a notice's own page. */
    public const string OFF_LINE = 'Off: nothing in this group is sent to anyone.';

    /** The groups in the order the catalogue draws them. */
    public const array ORDER = [NotificationGroup::BillingAndAccount, NotificationGroup::ClassesAndEvents, NotificationGroup::Security, NotificationGroup::Roles];

    /**
     * @param  NotificationGroup  $group  The group.
     * @param  ?Setting  $setting  Its switch as read; null where it was not read.
     */
    public function __construct(
        public NotificationGroup $group,
        public ?Setting $setting,
    ) {}

    /**
     * The key of a group's switch: `notificationsOnBillingAndAccount`.
     *
     * @param  NotificationGroup  $group  The group.
     */
    public static function settingKey(NotificationGroup $group): string
    {
        return 'notificationsOn'.ucfirst($group->value);
    }

    /**
     * A group's name: "Billing and account".
     *
     * @param  NotificationGroup  $group  The group.
     */
    public static function title(NotificationGroup $group): string
    {
        return match ($group) {
            NotificationGroup::BillingAndAccount => 'Billing and account',
            NotificationGroup::ClassesAndEvents => 'Classes and events',
            NotificationGroup::Security => 'Security',
            NotificationGroup::Roles => 'Roles',
        };
    }

    /**
     * Whether the group is on, as its switch was read; null where it was not read.
     */
    public function isOn(): ?bool
    {
        return $this->setting === null ? null : $this->setting->value === true;
    }
}
