<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar\Tests;

use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use Plugins\GoogleCalendar\GoogleCalendarApi;
use Plugins\GoogleCalendar\GoogleCalendarPlugin;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\MemoryLogger;

/**
 * The Google Calendar plugin as a test drives it: made as the registry makes it, with complete settings
 * unless a test changes them, its clock stopped, its store in memory and Google recorded.
 */
final class GoogleCalendarHarness
{
    /** The time its clock shows. */
    public readonly \DateTimeImmutable $now;

    /** Google, recorded. */
    public readonly RecordedGoogleCalendar $google;

    /** The log. */
    public readonly MemoryLogger $log;

    /**
     * Everything the plugin is given, fresh.
     */
    public function __construct()
    {
        $this->google = new RecordedGoogleCalendar;
        $this->now = new \DateTimeImmutable('@'.$this->google->now);
        $this->log = new MemoryLogger;
    }

    /**
     * Complete settings, as an admin saves them.
     *
     * @return array<string, string>
     */
    public static function settings(): array
    {
        return [
            'serviceAccountKey' => RecordedGoogleCalendar::keyFile(),
            'calendarId' => RecordedGoogleCalendar::CALENDAR_ID,
        ];
    }

    /**
     * The plugin, with the settings changed as given: a null value is a setting left unset.
     *
     * @param  array<string, ?string>  $changes  The settings to change.
     */
    public function plugin(array $changes = []): GoogleCalendarPlugin
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (?string $value): bool => $value !== null);

        return new GoogleCalendarPlugin(
            new PluginContext('GoogleCalendar', new PluginSettings($settings), new MemoryPluginStore),
            new GoogleCalendarApi($this->google->http),
            new StoppedClock($this->now),
            $this->log,
        );
    }
}
