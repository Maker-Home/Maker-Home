<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\SettingsReader;
use App\Support\Notifications\TextSettings;
use App\Support\System\SystemSettings;
use Psr\Clock\ClockInterface;

/**
 * The decent hours texts keep to (docs/design.md NTF-7): from the first hour the settings give up to the
 * second, in the organization's time zone. Outside them no text is sent: a notice goes on its other
 * channels, and a step of a sequence that may go by text waits for the hours to come.
 */
final readonly class TextHours
{
    /**
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  The hours and the time zone.
     */
    public function __construct(
        private ClockInterface $clock,
        private SettingsReader $settings,
    ) {}

    /**
     * Whether a text may be sent now.
     */
    public function decentNow(): bool
    {
        $zone = new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $hour = (int) \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone)->format('G');

        return $hour >= $this->settings->integer(TextSettings::DECENT_FROM) && $hour < $this->settings->integer(TextSettings::DECENT_UNTIL);
    }
}
