<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Enums\Notifications\Channel;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\SequenceStep;
use PHPUnit\Framework\TestCase;

/**
 * A step of a sequence as a structured setting holds it (docs/design.md NTF-4, decision 34): written and
 * read back the same, and anything that is not a step answered with what is wrong with it.
 */
final class SequenceStepTest extends TestCase
{
    public function test_a_step_is_read_back_as_it_was_written(): void
    {
        $step = new SequenceStep(3, 'recovery.paymentProblem', [Channel::ChatDirectMessage, Channel::Text]);

        $read = SequenceStep::fromSetting($step->toSetting());

        $this->assertSame(['afterDays' => 3, 'notification' => 'recovery.paymentProblem', 'channels' => ['chatDirectMessage', 'text']], $step->toSetting());
        $this->assertEquals($step, $read);
    }

    public function test_a_step_is_read_whatever_order_its_fields_come_in(): void
    {
        $step = SequenceStep::fromSetting(['notification' => 'a.key', 'channels' => ['email', 'text'], 'afterDays' => 3]);

        $this->assertInstanceOf(SequenceStep::class, $step);
        $this->assertSame(['afterDays' => 3, 'notification' => 'a.key', 'channels' => ['email', 'text']], $step->toSetting());
    }

    public function test_what_is_not_a_step_says_what_is_wrong(): void
    {
        $step = static fn (mixed $days, mixed $key, mixed $channels): array => ['afterDays' => $days, 'notification' => $key, 'channels' => $channels];

        $this->assertIsString(SequenceStep::fromSetting('a step'));
        $this->assertIsString(SequenceStep::fromSetting(['afterDays' => 0, 'notification' => 'a.key']), 'A step has all three fields.');
        $this->assertIsString(SequenceStep::fromSetting([...$step(0, 'a.key', ['email']), 'note' => 'more']), 'A step has no other field.');
        $this->assertIsString(SequenceStep::fromSetting($step(-1, 'a.key', ['email'])));
        $this->assertIsString(SequenceStep::fromSetting($step(NotificationSequence::MOST_DAYS + 1, 'a.key', ['email'])));
        $this->assertIsString(SequenceStep::fromSetting($step('3', 'a.key', ['email'])));
        $this->assertIsString(SequenceStep::fromSetting($step(0, 'Not A Key', ['email'])));
        $this->assertIsString(SequenceStep::fromSetting($step(0, 'a.key', [])));
        $this->assertIsString(SequenceStep::fromSetting($step(0, 'a.key', ['email', 'email'])));
        $this->assertIsString(SequenceStep::fromSetting($step(0, 'a.key', ['pigeon'])));
    }
}
