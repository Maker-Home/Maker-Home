<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\Sessions\TimedSessions;

/**
 * Whether a class is timed, as the events part asks it (docs/design.md INS-2, INS-3): only where the
 * arrangement in force is by the hour, by the hours really taught, its own or its program's. Asked of a list
 * in a fixed number of statements, and of no class while the migration is pending.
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

    public function test_a_list_is_asked_in_a_fixed_number_of_statements(): void
    {
        [, $as] = $this->payAdmin();
        $make = function (int $count) use ($as): array {
            $sessions = [];
            for ($index = 0; $index < $count; $index++) {
                [$session] = $this->taughtClass();
                $this->setProgram($this->programOf($session), ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => $index % 2 === 0 ? 'taught' : 'scheduled'], $as)->assertStatus(200);
                $sessions[] = $session;
            }

            return $sessions;
        };
        $two = $make(2);
        $ten = $make(10);
        $timed = $this->app->make(TimedSessions::class);
        $timed->listTimed($two);

        $this->assertSame($this->statementsOf(static fn (): array => $timed->listTimed($two)), $this->statementsOf(static fn (): array => $timed->listTimed($ten)));
        $this->assertSame([$ten[0]->id, $ten[2]->id, $ten[4]->id, $ten[6]->id, $ten[8]->id], $timed->listTimed($ten));
    }
}
