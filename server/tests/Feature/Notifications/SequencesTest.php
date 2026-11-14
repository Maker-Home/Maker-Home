<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Services\Notifications\Sequences;
use App\Services\Notifications\SequenceStepSends;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationSequences;
use App\Support\Notifications\SequenceStep;
use App\Support\Notifications\Wording;
use App\Support\PublicId;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\ScriptedReason;
use Tests\Support\Notifications\ScriptedSequenceReceivers;

/**
 * Sequences of notifications (docs/design.md NTF-4, PAY-23, decisions 31 and 34): a step is sent on its
 * day, on its own channels, widening as the sequence goes; each step is sent once; a step whose reason no
 * longer holds is not sent and no later step is; a start rolled back starts nothing; a step a transport
 * could not take waits for the next run and tells nobody twice; the steps are a setting an admin changes,
 * held to the same check as the defaults.
 */
final class SequencesTest extends NotificationChoicesTestCase
{
    private ScriptedReason $reason;

    private ScriptedSequenceReceivers $receivers;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->reason = new ScriptedReason;
        $this->app->instance(ScriptedReason::class, $this->reason);
        $this->receivers = new ScriptedSequenceReceivers;
        $this->app->instance(ScriptedSequenceReceivers::class, $this->receivers);
    }

    public function test_each_step_is_sent_on_its_day_on_its_own_channels_and_once(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat']);
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email]), new SequenceStep(3, 'test.reminder', [Channel::Email, Channel::ChatDirectMessage])]);
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $plugin);
        $this->receivers->people[$subject->value] = [$person];
        $this->start($sequence, $subject);

        $this->runSteps();
        $this->runSteps();
        $this->travel(2)->days();
        $this->runSteps();
        $afterDayTwo = $this->carried();
        $this->travel(1)->days();
        $this->runSteps();
        $this->runSteps();

        $this->assertSame([['email', $this->emailOf($person)]], $afterDayTwo, 'The first step went at once, once, and the second waited for its day.');
        $this->assertSame([['email', $this->emailOf($person)], ['email', $this->emailOf($person)], ['chat', $account]], $this->carried(), 'The second step went on both its channels, once.');
        $this->assertSame(['sent', 'sent'], $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $subject->value));
    }

    public function test_a_step_whose_reason_no_longer_holds_is_not_sent_and_later_steps_stop(): void
    {
        $this->transport();
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email]), new SequenceStep(3, 'test.reminder', [Channel::Email]), new SequenceStep(7, 'test.reminder', [Channel::Email])]);
        $person = $this->knownPerson();
        $this->receivers->people[$subject->value] = [$person];
        $this->start($sequence, $subject);
        $this->runSteps();

        $this->reason->holds = false;
        $this->travel(3)->days();
        $this->runSteps();
        $this->reason->holds = true;
        $this->travel(4)->days();
        $this->runSteps();

        $this->assertCount(1, $this->carried(), 'Only the first step went.');
        $this->assertSame(['sent', 'stopped'], $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $subject->value), 'No step follows the one that stopped.');
    }

    public function test_a_sequence_started_twice_is_one_and_a_start_rolled_back_starts_nothing(): void
    {
        $this->transport();
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $rolledBack = $this->ids->next();
        $person = $this->knownPerson();
        $this->receivers->people[$subject->value] = [$person];
        $this->receivers->people[$rolledBack->value] = [$person];
        $sequences = $this->app->make(Sequences::class);

        $first = DB::transaction(static fn (): bool => $sequences->start($sequence->key, $subject));
        $second = DB::transaction(static fn (): bool => $sequences->start($sequence->key, $subject));
        try {
            DB::transaction(static function () use ($sequences, $sequence, $rolledBack): void {
                $sequences->start($sequence->key, $rolledBack);

                throw new \RuntimeException('The change the start belonged to failed.');
            });
        } catch (\RuntimeException) {
        }
        $this->runSteps();

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertSame([], $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $rolledBack->value));
        $this->assertCount(1, $this->carried());
    }

    public function test_a_step_a_transport_cannot_take_now_waits_for_the_next_run_and_tells_nobody_twice(): void
    {
        $this->transport();
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $reached = $this->knownPerson();
        $waiting = $this->knownPerson();
        $this->receivers->people[$subject->value] = [$reached, $waiting];
        $this->outbox->unavailable[$this->emailOf($waiting)] = 1;
        $this->start($sequence, $subject);

        $this->runSteps();
        $states = $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $subject->value);
        $this->runSteps();

        $this->assertSame(['waiting'], $states);
        $this->assertSame([['email', $this->emailOf($reached)], ['email', $this->emailOf($waiting)]], $this->carried(), 'Each person was told once.');
        $this->assertSame(['sent'], $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $subject->value));
    }

    public function test_a_step_that_may_go_by_text_waits_for_the_decent_hours(): void
    {
        $this->transport(['carriesEmail', 'carriesText']);
        $this->declareTextNotice(reason: ScriptedReason::class);
        $sequence = new NotificationSequence('test.textedSequence', ScriptedSequenceReceivers::class, [new SequenceStep(0, 'recovery.paymentProblem', [Channel::Text, Channel::Email])]);
        $this->declareSequence($sequence);
        $subject = $this->ids->next();
        $person = $this->knownPerson();
        $this->consent($person, $this->phone($person, '+1 555 010 4499'));
        $this->receivers->people[$subject->value] = [$person];
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(3, 0));
        $this->start($sequence, $subject);

        $this->runSteps();
        $atNight = $this->carried();
        $this->travelTo(CarbonImmutable::now('UTC')->setTime(10, 0));
        $this->runSteps();

        $this->assertSame([], $atNight);
        $this->assertEqualsCanonicalizing([['text', '+15550104499'], ['email', $this->emailOf($person)]], $this->carried(), 'In the decent hours the step went on both its channels.');
    }

    public function test_the_steps_are_a_setting_held_to_their_check(): void
    {
        [$sequence] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $this->declareNotification();
        $checks = $this->app->make(SettingChecks::class);
        $sequences = $this->app->make(NotificationSequences::class);
        $step = static fn (int $days, string $key, array $channels): array => ['afterDays' => $days, 'notification' => $key, 'channels' => $channels];

        $this->assertSame('sequenceStepsTestReminders', $sequence->settingName());
        $this->assertNull($checks->problem($sequence->settingName(), [$step(0, 'test.reminder', ['email']), $step(2, 'test.reminder', ['email', 'chatDirectMessage'])]));
        $this->assertSame('Step 0 goes on text, which test.reminder does not go on.', $checks->problem($sequence->settingName(), [$step(0, 'test.reminder', ['text'])]));
        $this->assertSame('Step 1 is due before the step that comes before it.', $checks->problem($sequence->settingName(), [$step(3, 'test.reminder', ['email']), $step(1, 'test.reminder', ['email'])]));
        $this->assertStringContainsString('names no check that its reason still holds', (string) $checks->problem($sequence->settingName(), [$step(0, $this->declareNotification()->key, ['email'])]));
        $this->assertStringContainsString('which is no notification', (string) $checks->problem($sequence->settingName(), [$step(0, 'test.noSuchNotice', ['email'])]));
        $this->assertNotNull($checks->problem($sequence->settingName(), []));
        $this->assertSame([], $sequences->defaultProblems());
        $this->expectException(\LogicException::class);
        $sequences->declare($sequence);
    }

    /**
     * Declare the reminder the steps send and a sequence of steps of it, about a new record.
     *
     * @param  list<SequenceStep>  $steps  The sequence's default steps.
     * @return array{0: NotificationSequence, 1: PublicId} The sequence, and the record it will be about.
     */
    private function sequence(array $steps): array
    {
        $this->app->make(NotificationCatalogue::class)->declare(new NotificationEntry(
            key: 'test.reminder',
            hook: null,
            receivers: null,
            audience: Audience::Payer,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('A reminder', 'Hello {name}. This is a reminder.'), Wording::short('Hello {name}. This is a reminder.')],
            samples: ['name' => 'Sample Person'],
            reason: ScriptedReason::class,
        ));
        $sequence = new NotificationSequence('test.reminders', ScriptedSequenceReceivers::class, $steps);
        $this->declareSequence($sequence);

        return [$sequence, $this->ids->next()];
    }

    /**
     * Declare a sequence, with its setting at its default steps.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     */
    private function declareSequence(NotificationSequence $sequence): void
    {
        $this->app->make(NotificationSequences::class)->declare($sequence);
        $this->settings->set($sequence->settingName(), $sequence->defaultSetting());
    }

    /**
     * Start a sequence, in a transaction as the part that starts one does.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subject  The record it is about.
     */
    private function start(NotificationSequence $sequence, PublicId $subject): void
    {
        $sequences = $this->app->make(Sequences::class);
        $this->assertTrue(DB::transaction(static fn (): bool => $sequences->start($sequence->key, $subject)));
    }

    /**
     * Run the scheduled job once, as the schedule runs it.
     */
    private function runSteps(): void
    {
        $this->actors->actingAs(FakeActorContext::job(SendDueSequenceSteps::key()), function (): bool {
            $this->app->call([new SendDueSequenceSteps, 'handle']);

            return true;
        });
    }
}
