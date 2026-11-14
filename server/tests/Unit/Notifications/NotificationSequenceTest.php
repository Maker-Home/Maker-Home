<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Enums\Notifications\Channel;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\SequenceStep;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\ScriptedSequenceReceivers;

/**
 * A sequence as a part declares it (docs/design.md NTF-4, decision 34): a key of a notification key's
 * shape, at least one step, and the setting its steps are kept in, named from its key.
 */
final class NotificationSequenceTest extends TestCase
{
    public function test_its_steps_are_kept_in_a_setting_named_for_its_key_starting_from_its_defaults(): void
    {
        $sequence = new NotificationSequence('recovery.dues', ScriptedSequenceReceivers::class, [new SequenceStep(0, 'recovery.paymentProblem', [Channel::Email])]);

        $this->assertSame('sequenceStepsRecoveryDues', $sequence->settingName());
        $this->assertSame([['afterDays' => 0, 'notification' => 'recovery.paymentProblem', 'channels' => ['email']]], $sequence->defaultSetting());
    }

    public function test_a_key_of_the_wrong_shape_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new NotificationSequence('Recovery dues', ScriptedSequenceReceivers::class, [new SequenceStep(0, 'recovery.paymentProblem', [Channel::Email])]);
    }

    public function test_a_sequence_with_no_step_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new NotificationSequence('recovery.dues', ScriptedSequenceReceivers::class, []);
    }
}
