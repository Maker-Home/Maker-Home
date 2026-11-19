<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Support\Hooks\HookAnnouncement;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;

/**
 * The values every notice about a person is filled with (docs/design.md MSG-2, OPS-9, SEC-14): the
 * person's name, what the organization calls itself, and when it happened, in the organization's time
 * zone. The name is a value a person typed, so a message to an address nobody confirmed carries a
 * neutral word in its place (R80).
 */
final readonly class NoticeValues
{
    /** The parameters, with the made-up value a preview shows for each. */
    public const array SAMPLES = ['name' => 'Sample Person', 'organization' => 'Organization name', 'when' => 'the day and time it happened'];

    /** The parameters a person typed, with the neutral text put in their place for an address nobody confirmed. */
    public const array TYPED = ['name' => 'there'];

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
        return ['name' => $person->display_name, ...$this->general($hook)];
    }

    /**
     * The values of a notice about a hook that names nobody in particular, such as a post to a shared
     * place: the organization's name and when it happened.
     *
     * @param  HookAnnouncement  $hook  The hook.
     * @return array{organization: string, when: string}
     */
    public function general(HookAnnouncement $hook): array
    {
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);

        return [
            'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME),
            'when' => CarbonImmutable::instance($hook->happenedAt)->setTimezone(in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC')->format('Y-m-d H:i T'),
        ];
    }
}
