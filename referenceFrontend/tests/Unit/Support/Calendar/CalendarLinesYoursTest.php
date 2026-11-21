<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\ApiClient\CalendarEvent as Answer;
use App\Support\Calendar\CalendarEvent;
use App\Support\Calendar\CalendarLines;
use App\Support\Calendar\CalendarQuery;
use App\Support\Calendar\CalendarSpan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * A line's button and its mark from what the server says the event is to the caller (`yours`,
 * docs/design.md EVT-3): "Register", leading, where the server says they may register; "Details"
 * otherwise and for a visitor; and "You are registered" where the server names a registration of theirs,
 * confirmed or still being paid.
 */
final class CalendarLinesYoursTest extends TestCase
{
    /**
     * The line for an answer, over the list's span from today.
     *
     * @param  array<string, mixed>  $yours  What the event is to the caller; empty for a visitor.
     */
    private static function line(array $yours): CalendarEvent
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $answer = C::event('event', 'A class', $today->modify('+2 days')->setTime(18, 0), ['yours' => $yours === [] ? null : $yours]);
        $line = CalendarLines::line(Answer::fromArray($answer), '/events/'.$answer['id'], new \DateTimeZone('UTC'), CalendarSpan::of(new CalendarQuery, $today));
        self::assertNotNull($line);

        return $line;
    }

    public function test_where_the_server_says_the_caller_may_register_the_button_reads_register_and_leads(): void
    {
        $line = self::line(['registrationId' => null, 'registrationState' => null, 'mayRegister' => true, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'fullRefundUntil' => null, 'mayCancel' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'noShow' => null, 'mayTakeAttendance' => false, 'restsOn' => [], 'heldUp' => []]);

        $this->assertSame([CalendarLines::REGISTER, true, false], [$line->action, $line->actionLeads, $line->mine]);
    }

    public function test_where_something_is_missing_the_button_reads_details(): void
    {
        $line = self::line(['registrationId' => null, 'registrationState' => null, 'mayRegister' => false, 'missing' => ['code' => 'eventFull', 'words' => 'This event is full.'], 'toSign' => [], 'paymentUnderWay' => false, 'fullRefundUntil' => null, 'mayCancel' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'noShow' => null, 'mayTakeAttendance' => false, 'restsOn' => [], 'heldUp' => []]);

        $this->assertSame([CalendarLines::ACTION, false, false], [$line->action, $line->actionLeads, $line->mine]);
    }

    public function test_a_visitor_reads_details(): void
    {
        $line = self::line([]);

        $this->assertSame([CalendarLines::ACTION, false, false], [$line->action, $line->actionLeads, $line->mine]);
    }

    public function test_a_registration_confirmed_or_being_paid_marks_the_line_as_the_callers(): void
    {
        foreach (['confirmed', 'awaitingPayment'] as $state) {
            $line = self::line(['registrationId' => A::id('registration'), 'registrationState' => $state, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'fullRefundUntil' => null, 'mayCancel' => true, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'noShow' => null, 'mayTakeAttendance' => false, 'restsOn' => [], 'heldUp' => []]);

            $this->assertTrue($line->mine, $state);
            $this->assertSame(CalendarLines::ACTION, $line->action);
        }
    }
}
