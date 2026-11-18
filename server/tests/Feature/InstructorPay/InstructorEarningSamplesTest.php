<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use Database\Fixtures\Samples\InstructorEarningSamples;
use Database\Fixtures\Samples\SampleContext;
use Database\Fixtures\Samples\SampleSize;

/**
 * The sample set's chapter of what instructors earned (docs/design.md INS-5): beside a line of another
 * class that waits, it approves the first line of the set's own submitted class and nothing else, and a
 * second load approves nothing.
 */
final class InstructorEarningSamplesTest extends EarningsTestCase
{
    public function test_a_load_approves_the_first_line_of_the_sets_class_and_no_line_of_another(): void
    {
        [$other, [$otherTeacher]] = $this->taughtClass();
        $this->arrange($other, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $this->submitLast($other, $otherTeacher);
        [$event, [$first]] = $this->taughtClass(2);
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $this->submitLast($event, $first);
        $context = new SampleContext(SampleSize::whole(), new \DateTimeImmutable, new \DateTimeImmutable);
        $context->people = [$first];
        $context->admin = $this->people->withSignIn();
        $chapter = $this->app->make(InstructorEarningSamples::class);

        $this->assertSame(1, $chapter->catchUp($context));
        $this->assertSame(0, $chapter->catchUp($context), 'A second load approves nothing.');

        $approved = fn (int $lineKey): bool => $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $lineKey)->exists();
        $lines = array_values($this->stored(InstructorEarning::class)->where('event_id', $event->id)->orderBy('id')->pluck('id')->all());
        $this->assertCount(2, $lines);
        $this->assertSame([true, false], [$approved((int) $lines[0]), $approved((int) $lines[1])], 'The first line of the class alone.');
        $this->assertFalse($approved($this->earningsOf($other)[$otherTeacher->id][0]->id), 'A line of another class is never approved.');
    }
}
