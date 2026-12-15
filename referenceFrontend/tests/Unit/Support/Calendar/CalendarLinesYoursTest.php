<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Calendar;

use App\ApiClient\Session as Answer;
use App\Support\Calendar\CalendarLines;
use App\Support\Calendar\CalendarSession;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * A line's button and its mark from what the server says the session is to the caller (`yours`,
 * docs/design.md EVT-3): "Register", leading, where the server says they may register; "Details"
 * otherwise and for a visitor; and "You are registered" where the server names a registration of theirs,
 * confirmed or still being paid.
 */
final class CalendarLinesYoursTest extends TestCase
{
    /**
     * The line for an answer.
     *
     * @param  array<string, mixed>  $yours  What the session is to the caller; empty for a visitor.
     */
    private static function line(array $yours): CalendarSession
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $answer = C::session('event', 'A class', $today->modify('+2 days')->setTime(18, 0), ['yours' => $yours === [] ? null : $yours]);

        return CalendarLines::line(Answer::fromArray($answer), '/sessions/'.$answer['id'], new \DateTimeZone('UTC'));
    }

    public function test_where_the_server_says_the_caller_may_register_the_button_reads_register_and_leads(): void
    {
        $line = self::line(['registration' => null, 'mayRegister' => true, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]);

        $this->assertSame([CalendarLines::REGISTER, true, false], [$line->action, $line->actionLeads, $line->mine]);
    }

    public function test_where_something_is_missing_the_button_reads_details(): void
    {
        $line = self::line(['registration' => null, 'mayRegister' => false, 'missing' => ['code' => 'sessionFull', 'words' => 'This session is full.'], 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]);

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
            $line = self::line(['registration' => C::yoursRegistration(A::id('registration'), state: $state), 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false]);

            $this->assertTrue($line->mine, $state);
            $this->assertSame(CalendarLines::ACTION, $line->action);
        }
    }
}
