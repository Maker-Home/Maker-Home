<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Enums\CalendarSeats;
use App\Enums\CalendarShow;
use App\Enums\CalendarTone;
use App\Services\Admin\OrganizationTime;
use App\Support\Api\ShownRefusal;
use App\Support\Calendar\CalendarEvent;
use Psr\Clock\ClockInterface;

/**
 * The sample words the component page draws its parts with (App\Http\Controllers\Kit\ShowComponents):
 * a refusal of the kind the API gives, and a few lines of the calendar, each at a time counted from
 * today, so the page shows the calendar full on any day. None of it is a record: the component page is
 * served in development and testing alone, and no other page draws a sample.
 */
final readonly class ComponentSamples
{
    /**
     * @param  ClockInterface  $clock  The clock.
     * @param  OrganizationTime  $organization  The organization's time zone, in which the calendar is drawn.
     */
    public function __construct(
        private ClockInterface $clock,
        private OrganizationTime $organization,
    ) {}

    /**
     * A refusal of the kind the API gives, to show how one is drawn.
     */
    public function refusal(): ShownRefusal
    {
        return new ShownRefusal('malformed', 'Some of what was entered needs another look.', ['email' => 'This is not an email address.']);
    }

    /**
     * Now, in the organization's time zone.
     */
    public function today(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone());
    }

    /**
     * A few lines of the calendar over the coming days, one of each kind of mark.
     *
     * @param  string  $href  Where each line leads, as the component page has no event to open.
     * @return list<CalendarEvent>
     */
    public function events(string $href): array
    {
        $today = $this->today()->setTime(0, 0);
        $at = static fn (int $days, int $hour, int $minute): \DateTimeImmutable => $today->modify('+'.$days.' days')->setTime($hour, $minute);

        return [
            new CalendarEvent($href, 'Drop-in', CalendarTone::Open, 'Open night', $at(1, 19, 0), $at(1, 22, 0), 'The whole space', 'No sign-up needed', CalendarSeats::NoSignUp, 'Free', null, 'Details', false, matches: [CalendarShow::Free]),
            new CalendarEvent($href, 'Course · 4 evenings', CalendarTone::Teaching, 'Introduction to welding', $at(2, 18, 30), $at(2, 21, 0), 'Room one', '5 seats left', CalendarSeats::Plenty, '$220', 'members $160', 'Register', true, asks: ['16 and over'], matches: [CalendarShow::Classes]),
            new CalendarEvent($href, 'Class', CalendarTone::Teaching, 'Safety class', $at(4, 10, 0), $at(4, 13, 0), 'Room two', '3 seats left', CalendarSeats::Few, '$40', 'members free', 'Register', true, mine: true, asks: ['Grants a sample certification'], matches: [CalendarShow::Classes, CalendarShow::Mine]),
            new CalendarEvent($href, 'Class', CalendarTone::Teaching, 'Laser cutter basics', $at(4, 14, 0), $at(4, 16, 30), 'Room three', 'Full', CalendarSeats::Full, '$60', 'members $35', 'Join the waitlist', false, matches: [CalendarShow::Classes]),
            new CalendarEvent($href, 'Make and take', CalendarTone::Plain, 'Cutting boards', $at(11, 13, 0), $at(11, 16, 0), 'Room two', '8 seats left', CalendarSeats::Plenty, '$55', 'members $40', 'Register', true, lacks: ['Needs a sample certification']),
        ];
    }
}
