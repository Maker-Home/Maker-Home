<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Support\Hooks\HookAnnouncement;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;

/**
 * The values every notice about a person is filled with (docs/design.md MSG-2, OPS-9): the person's
 * name, what the organization calls itself, and when it happened, in the organization's time zone.
 */
final readonly class NoticeValues
{
    /** The parameters, with the made-up value a preview shows for each. */
    public const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'when' => 'the day and time it happened'];

    /**
     * @param  SettingsReader  $settings  The organization's name and time zone.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * The values of a notice to a person about a hook.
     *
     * @param  Person  $person  The person.
     * @param  HookAnnouncement  $hook  The hook.
     * @return array<string, string>
     */
    public function of(Person $person, HookAnnouncement $hook): array
    {
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);

        return [
            'name' => $person->name,
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'when' => CarbonImmutable::instance($hook->happenedAt)->setTimezone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC')->format('Y-m-d H:i T'),
        ];
    }
}
