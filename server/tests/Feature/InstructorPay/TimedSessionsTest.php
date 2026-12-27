<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\Sessions\TimedSessions;

/**
 * Whether a class is timed, as the events part asks it: only where the arrangement in force is by the hours really
 * taught (INS-2, INS-3).
 */
final class TimedSessionsTest extends InstructorPayTestCase
{
    public function test_only_by_the_hours_taught_is_timed_whether_the_classs_own_or_its_programs(): void
    {
        [$session] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $as] = $this->payAdmin();
        $timed = $this->app->make(TimedSessions::class);

        $this->assertFalse($timed->isTimed($session), 'none set');
        $cases = [
            'none' => [['type' => 'none'], false],
            'a flat fee' => [['type' => 'flat', 'amount' => $this->amount(5000)], false],
            'by the hours scheduled' => [['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'scheduled'], false],
            'by the head' => [['type' => 'perAttendee', 'amount' => $this->amount(500)], false],
            'a share of the fees' => [['type' => 'feePercent', 'percent' => 30, 'materialsFeeCounts' => false], false],
            'by the hours taught' => [['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], true],
        ];
        foreach ($cases as $case => [$body, $expected]) {
            $this->setProgram($program, $body, $as)->assertStatus(200);
            $this->assertSame($expected, $timed->isTimed($session), "The program's arrangement: {$case}.");
        }
        $this->setSession($session, ['type' => 'flat', 'amount' => $this->amount(5000)], $as)->assertStatus(200);
        $this->assertFalse($timed->isTimed($session), 'The class\'s own flat fee stands over its program\'s hours taught.');
        $this->setProgram($program, ['type' => 'none'], $as)->assertStatus(200);
        $this->setSession($session, ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], $as)->assertStatus(200);
        $this->assertTrue($timed->isTimed($session), 'The class\'s own hours taught.');
    }
}
