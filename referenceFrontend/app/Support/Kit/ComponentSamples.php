<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Enums\CalendarSeats;
use App\Enums\CalendarTone;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\MoneyAmount;
use App\Support\Api\ShownRefusal;
use App\Support\Calendar\CalendarEvent;
use Psr\Clock\ClockInterface;

/**
 * The sample words the component page draws its parts with (App\Http\Controllers\Kit\ShowComponents):
 * a refusal of the type the API gives, and a few lines of the calendar, each at a time counted from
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
     * A refusal of the type the API gives, to show how one is drawn.
     */
    public function refusal(): ShownRefusal
    {
        return new ShownRefusal('malformed', 'Some of what was entered needs another look.', ['email' => 'This is not an email address.']);
    }

    /**
     * A sample amount as the public pages write a price, in the currency readOrganization answers, or in
     * dollars, as the sketches were drawn, where it cannot be read.
     *
     * @param  int  $minorUnits  The amount in minor units.
     */
    public function amount(int $minorUnits): string
    {
        return MoneyAmount::shown($minorUnits, $this->organization->organization()->currency ?? 'USD');
    }

    /**
     * Now, in the organization's time zone.
     */
    public function today(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone());
    }

    /**
     * A few lines of the calendar over the coming days, one of each type of mark.
     *
     * @param  string  $href  Where each line leads, as the component page has no event to open.
     * @return list<CalendarEvent>
     */
    public function events(string $href): array
    {
        $today = $this->today()->setTime(0, 0);
        $at = static fn (int $days, int $hour, int $minute): \DateTimeImmutable => $today->modify('+'.$days.' days')->setTime($hour, $minute);

        return [
            new CalendarEvent($href, 'Drop-in', CalendarTone::Open, 'Open night', $at(1, 19, 0), $at(1, 22, 0), 'The whole space', 'No sign-up needed', CalendarSeats::NoSignUp, 'Free', null, 'Details', false),
            new CalendarEvent($href, 'Course · 4 evenings', CalendarTone::Teaching, 'Introduction to welding', $at(2, 18, 30), $at(2, 21, 0), 'Room one', '5 seats left', CalendarSeats::Plenty, '$220.00', 'members $160.00', 'Register', true, asks: ['16 and over']),
            new CalendarEvent($href, 'Class', CalendarTone::Teaching, 'Safety class', $at(4, 10, 0), $at(4, 13, 0), 'Room two', '3 seats left', CalendarSeats::Few, '$40.00', 'members free', 'Register', true, mine: true, asks: ['Grants a sample certification']),
            new CalendarEvent($href, 'Class', CalendarTone::Teaching, 'Laser cutter basics', $at(4, 14, 0), $at(4, 16, 30), 'Room three', 'Full', CalendarSeats::Full, '$60.00', 'members $35.00', 'Join the waitlist', false),
            new CalendarEvent($href, 'Make and take', CalendarTone::Plain, 'Cutting boards', $at(11, 13, 0), $at(11, 16, 0), 'Room two', '8 seats left', CalendarSeats::Plenty, '$55.00', 'members $40.00', 'Register', true, lacks: ['Needs a sample certification']),
        ];
    }

    /**
     * The lines of the visitor's home as the approved sketch shows it, with placeholder words: one of
     * each type of card it draws, a drop-in, a class of several meetings, a class with a few seats left,
     * a full one, a free one and one that asks what the person lacks. Each leads to the panel as a
     * visitor sees it, but the class of several meetings, which leads to the panel as a member sees it.
     *
     * @param  string  $visitorPanel  The address of the panel as a visitor sees it.
     * @param  string  $memberPanel  The address of the panel as a member sees it.
     * @return list<CalendarEvent>
     */
    public function sketchEvents(string $visitorPanel, string $memberPanel): array
    {
        $today = $this->today()->setTime(0, 0);
        $at = static fn (int $days, int $hour, int $minute): \DateTimeImmutable => $today->modify('+'.$days.' days')->setTime($hour, $minute);

        return [
            new CalendarEvent($visitorPanel, 'Drop-in', CalendarTone::Open, 'Sample open evening', $at(3, 19, 0), $at(3, 22, 0), 'Room one', 'No sign-up needed', CalendarSeats::NoSignUp, 'Free', null, 'Details', false),
            new CalendarEvent($memberPanel, 'Class · 4 Wednesdays', CalendarTone::Teaching, 'Another sample class', $at(4, 18, 30), $at(4, 21, 0), 'Room two', '5 seats left', CalendarSeats::Plenty, $this->amount(22000), 'members '.$this->amount(16000), 'Register', true, asks: ['16 and over']),
            new CalendarEvent($visitorPanel, 'Sample category', CalendarTone::Teaching, 'Sample class', $at(7, 10, 0), $at(7, 13, 0), 'Room one', '3 seats left', CalendarSeats::Few, $this->amount(4000), 'members free', 'Register', true, asks: ['Grants a sample certification']),
            new CalendarEvent($visitorPanel, 'Class', CalendarTone::Teaching, 'A full sample class', $at(7, 14, 0), $at(7, 16, 30), 'Room three', 'Full', CalendarSeats::Full, $this->amount(6000), 'members '.$this->amount(3500), 'Join the waitlist', false),
            new CalendarEvent($visitorPanel, 'Sample category', CalendarTone::Plain, 'A sample evening', $at(8, 14, 0), $at(8, 16, 0), 'Room two', '12 seats left', CalendarSeats::Plenty, 'Free', null, 'Register', true),
            new CalendarEvent($visitorPanel, 'Sample category', CalendarTone::Teaching, 'One more sample class', $at(14, 13, 0), $at(14, 16, 0), 'Room one', '8 seats left', CalendarSeats::Plenty, $this->amount(5500), 'members '.$this->amount(4000), 'Register', true, lacks: ['Needs a sample certification']),
        ];
    }
}
