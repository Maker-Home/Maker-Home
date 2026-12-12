<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\Events\TimedClasses;

/**
 * Whether a class is timed, as the events part asks it (docs/design.md INS-2, INS-3): only where the
 * arrangement in force is by the hour, by the hours really taught, its own or its course's. Asked of a list
 * in a fixed number of statements, and of no class while the migration is pending.
 */
final class TimedClassesTest extends InstructorPayTestCase
{
    public function test_only_by_the_hours_taught_is_timed_whether_the_classs_own_or_its_courses(): void
    {
        [$event] = $this->taughtClass();
        $course = $this->courseOf($event);
        [, $as] = $this->payAdmin();
        $timed = $this->app->make(TimedClasses::class);

        $this->assertFalse($timed->isTimed($event), 'none set');
        $cases = [
            'none' => [['type' => 'none'], false],
            'a flat fee' => [['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class'], false],
            'a flat fee for each meeting' => [['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'meeting'], false],
            'by the hours scheduled' => [['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'scheduled'], false],
            'by the head' => [['type' => 'perAttendee', 'amount' => $this->amount(500)], false],
            'a share of the fees' => [['type' => 'feePercent', 'percent' => 30, 'materialsFeeCounts' => false], false],
            'by the hours taught' => [['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], true],
        ];
        foreach ($cases as $case => [$body, $expected]) {
            $this->setCourse($course, $body, $as)->assertStatus(200);
            $this->assertSame($expected, $timed->isTimed($event), "The course's arrangement: {$case}.");
        }
        $this->setEvent($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class'], $as)->assertStatus(200);
        $this->assertFalse($timed->isTimed($event), 'The class\'s own flat fee stands over its course\'s hours taught.');
        $this->setCourse($course, ['type' => 'none'], $as)->assertStatus(200);
        $this->setEvent($event, ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => 'taught'], $as)->assertStatus(200);
        $this->assertTrue($timed->isTimed($event), 'The class\'s own hours taught.');
    }

    public function test_a_list_is_asked_in_a_fixed_number_of_statements(): void
    {
        [, $as] = $this->payAdmin();
        $make = function (int $count) use ($as): array {
            $events = [];
            for ($index = 0; $index < $count; $index++) {
                [$event] = $this->taughtClass();
                $this->setCourse($this->courseOf($event), ['type' => 'hourly', 'amount' => $this->amount(2500), 'hours' => $index % 2 === 0 ? 'taught' : 'scheduled'], $as)->assertStatus(200);
                $events[] = $event;
            }

            return $events;
        };
        $two = $make(2);
        $ten = $make(10);
        $timed = $this->app->make(TimedClasses::class);
        $timed->listTimed($two);

        $this->assertSame($this->statementsOf(static fn (): array => $timed->listTimed($two)), $this->statementsOf(static fn (): array => $timed->listTimed($ten)));
        $this->assertSame([$ten[0]->id, $ten[2]->id, $ten[4]->id, $ten[6]->id, $ten[8]->id], $timed->listTimed($ten));
    }
}
