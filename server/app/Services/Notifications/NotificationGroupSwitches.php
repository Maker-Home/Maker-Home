<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\NotificationGroups;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\NotificationGroup;
use App\Support\Notifications\NotificationSettings;

/**
 * Whether a group of notifications is on, by its switch (docs/design.md NTF-1, MIG-42): the setting
 * {@see NotificationSettings::groupOnKey()}, off until an admin turns it on, read as any setting is, so an
 * admin's change holds from the next request or job on.
 */
final readonly class NotificationGroupSwitches implements NotificationGroups
{
    /**
     * @param  SettingsReader  $settings  The switches.
     */
    public function __construct(
        private SettingsReader $settings,
    ) {}

    /**
     * Whether the notifications of a group are sent: its switch is on.
     *
     * @param  NotificationGroup  $group  The group.
     */
    #[\Override]
    public function isOn(NotificationGroup $group): bool
    {
        return $this->settings->boolean(NotificationSettings::groupOnKey($group));
    }
}
