<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarPlace;
use App\ApiClient\EventRepeatPattern;
use App\ApiClient\EventState;
use App\ApiClient\WhoCanComeLine;
use App\Support\Admin\Events\EventWords;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Admin\Events\EventsScreenTestCase as Answers;

final class EventWordsTest extends TestCase
{
    public function test_a_class_names_its_course_and_a_series_its_meetings_and_never_calls_a_series_a_course(): void
    {
        $meeting = Answers::calendarEvent()['meetings'][0];
        $series = CalendarEvent::fromArray(Answers::calendarEvent(['meetings' => [$meeting, [...$meeting, 'id' => 'SecondSecondSecondSe01', 'etag' => '"r5272cac9b3f8b936d819830bb4c1ab85"']]]));
        $general = CalendarEvent::fromArray(Answers::calendarEvent(['type' => 'generalEvent', 'course' => null]));

        $this->assertSame('A class of Sample course, a series of 2 meetings', EventWords::type($series));
        $this->assertSame('A general event', EventWords::type($general));
    }

    public function test_a_place_is_its_areas_name_online_or_its_own_words(): void
    {
        $this->assertSame('Area one', EventWords::place(CalendarPlace::fromArray(['type' => 'area', 'area' => ['id' => 'AreaAreaAreaAreaArea01', 'etag' => '"r7fe6c41685e6648445e5bf051f1ced16"', 'name' => 'Area one'], 'address' => null, 'words' => null])));
        $this->assertSame('Online', EventWords::place(CalendarPlace::fromArray(['type' => 'online', 'area' => null, 'address' => null, 'words' => null])));
        $this->assertSame('The fair grounds', EventWords::place(CalendarPlace::fromArray(['type' => 'elsewhere', 'area' => null, 'address' => null, 'words' => 'The fair grounds'])));
        $this->assertSame('No location yet', EventWords::place(null));
    }

    public function test_seats_say_what_the_server_answered(): void
    {
        $this->assertSame('3 left of 8', EventWords::seats(CalendarEvent::fromArray(Answers::calendarEvent(['seats' => ['limit' => 8, 'left' => 3, 'standing' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
        $this->assertSame('Full, of 4', EventWords::seats(CalendarEvent::fromArray(Answers::calendarEvent(['seats' => ['limit' => 4, 'left' => 0, 'standing' => 'full', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
        $this->assertSame('No seats: nobody registers here', EventWords::seats(CalendarEvent::fromArray(Answers::calendarEvent(['seats' => ['limit' => null, 'left' => null, 'standing' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]]))));
    }

    public function test_states_patterns_age_lines_and_days_read_in_plain_words(): void
    {
        $this->assertSame('Private', EventWords::state(EventState::Private));
        $this->assertSame('Withdrawn later', EventWords::state('withdrawnLater'));
        $this->assertSame('every 2 weeks', EventWords::patternDoes(EventRepeatPattern::EveryWeeks, 2));
        $this->assertSame('every week', EventWords::patternDoes(EventRepeatPattern::EveryWeeks, 1));
        $this->assertSame('From 0 to 15: does not attend', EventWords::ageLine(WhoCanComeLine::fromArray(['fromAge' => 0, 'untilAge' => 16, 'line' => 'notAtAll'])));
        $day = substr(Answers::at('+10 days'), 0, 10);
        $this->assertSame((new \DateTimeImmutable($day))->format('l j F Y'), EventWords::day($day));
    }
}
