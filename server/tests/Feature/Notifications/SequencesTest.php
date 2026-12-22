<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Capabilities\TextReplies;
use App\Contracts\Notifications\Notifier;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\NotificationTextConsentEnding;
use App\Enums\Notifications\Timing;
use App\Enums\SettingGroup;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Models\People\Person;
use App\Services\Notifications\Destinations;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Services\Notifications\Sequences;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Notifications\TextConsentRepository;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationSequences;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SequenceStep;
use App\Support\Notifications\SequenceStepChannels;
use App\Support\Notifications\TextSettings;
use App\Support\Notifications\Wording;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->swap(ScriptedReason::class, $this->reason);
        $this->receivers = new ScriptedSequenceReceivers;
        $this->swap(ScriptedSequenceReceivers::class, $this->receivers);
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
        $sequence = new NotificationSequence('test.textedSequence', ScriptedSequenceReceivers::class, [new SequenceStep(0, 'events.waitlistPlace', [Channel::Text, Channel::Email])]);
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

    public function test_a_step_before_the_anchor_is_read_refused_in_a_sequence_not_anchored_and_comes_after_the_steps_after_the_start(): void
    {
        [$plain] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $anchored = $this->anchoredSequence([new SequenceStep(0, 'test.reminder', [Channel::Email]), new SequenceStep(null, 'test.reminder', [Channel::Email], 7)]);
        $checks = $this->app->make(SettingChecks::class);
        $before = static fn (int $days): array => ['beforeDays' => $days, 'notification' => 'test.reminder', 'channels' => ['email']];
        $after = static fn (int $days): array => ['afterDays' => $days, 'notification' => 'test.reminder', 'channels' => ['email']];

        $read = SequenceStep::fromSetting($before(7));
        $this->assertInstanceOf(SequenceStep::class, $read);
        $this->assertSame([null, 7], [$read->afterDays, $read->beforeDays]);
        $this->assertSame(['beforeDays' => 7, 'notification' => 'test.reminder', 'channels' => ['email']], $read->toSetting());
        $this->assertIsString(SequenceStep::fromSetting([...$before(7), 'afterDays' => 1]), 'A step is due after the start or before the anchor, never both.');
        $this->assertSame('Step 1 is due some days before an anchor, which this sequence is not started with.', $checks->problem($plain->settingName(), [$after(0), $before(7)]));
        $this->assertNull($checks->problem($anchored->settingName(), [$after(0), $before(7), $before(0)]));
        $this->assertSame('Step 2 is due before the step that comes before it.', $checks->problem($anchored->settingName(), [$after(0), $before(0), $before(7)]));
        $this->assertSame('Step 2 is due some days after the start and follows a step due before the anchor: the steps due after the start come first.', $checks->problem($anchored->settingName(), [$after(0), $before(7), $after(3)]));
    }

    public function test_an_anchored_sequence_started_with_no_anchor_throws(): void
    {
        $anchored = $this->anchoredSequence([new SequenceStep(null, 'test.reminder', [Channel::Email], 0)]);
        $sequences = $this->app->make(Sequences::class);

        $this->expectException(\LogicException::class);
        DB::transaction(fn (): bool => $sequences->start($anchored->key, $this->ids->next()));
    }

    public function test_a_step_before_the_anchor_is_sent_on_its_day_and_one_already_past_at_the_start_is_passed_over(): void
    {
        $this->transport();
        $anchored = $this->anchoredSequence([
            new SequenceStep(0, 'test.reminder', [Channel::Email]),
            new SequenceStep(null, 'test.reminder', [Channel::Email], 7),
            new SequenceStep(null, 'test.reminder', [Channel::Email], 0),
        ]);
        $soon = $this->ids->next();
        $later = $this->ids->next();
        $this->receivers->people[$soon->value] = [$this->knownPerson()];
        $this->receivers->people[$later->value] = [$this->knownPerson()];
        $sequences = $this->app->make(Sequences::class);
        $now = CarbonImmutable::now();
        DB::transaction(static fn (): bool => $sequences->start($anchored->key, $soon, $now->addDays(3)));
        DB::transaction(static fn (): bool => $sequences->start($anchored->key, $later, $now->addDays(10)));
        $sends = $this->app->make(SequenceStepSends::class);

        $this->runSteps();
        $this->runSteps();
        $this->assertSame(['sent', 'sent', 'waiting'], $sends->statesOf($anchored->key, $soon->value), 'The step a week before a day three days off is passed over.');
        $this->assertSame(['sent', 'waiting'], $sends->statesOf($anchored->key, $later->value));
        $this->assertCount(2, $this->carried(), 'Only the two first steps went.');
        $this->travel(3)->days();
        $this->runSteps();
        $this->assertSame(['sent', 'sent', 'waiting'], $sends->statesOf($anchored->key, $later->value), 'A week before its day, the second step went.');
        $this->assertSame(['sent', 'sent', 'sent'], $sends->statesOf($anchored->key, $soon->value), 'On its day, the last step went.');
        $this->assertCount(4, $this->carried());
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
        $sequences->declare($sequence, SettingGroup::Communications);
    }

    /**
     * The cases of what a person chose and what a step names, each worked by hand under NTF-3 and D94:
     * what the person chose, the step's channels, the channel whose transport refuses at hand-over, and
     * the channels the step reached them on.
     *
     * @return array<string, array{0: list<string>, 1: list<string>, 2: ?string, 3: list<string>}>
     */
    public static function choicesAndSteps(): array
    {
        return [
            'email chosen, a step of chat and text' => [['email'], ['chatDirectMessage', 'text'], null, ['email']],
            'email chosen, a step of chat and text, email refused' => [['email'], ['chatDirectMessage', 'text'], 'email', ['chat']],
            'email chosen, a step of email, email refused' => [['email'], ['email'], 'email', ['chat']],
            'chat chosen, a step of email' => [['chatDirectMessage'], ['email'], null, ['chat']],
            'chat chosen, a step of email, chat refused' => [['chatDirectMessage'], ['email'], 'chatDirectMessage', ['email']],
            'chat chosen, a step of chat and text' => [['chatDirectMessage'], ['chatDirectMessage', 'text'], null, ['chat']],
            'chat chosen, a step of chat and text, chat refused' => [['chatDirectMessage'], ['chatDirectMessage', 'text'], 'chatDirectMessage', ['text']],
            'text chosen, a step of email' => [['text'], ['email'], null, ['email']],
            'text chosen, a step of email, email refused' => [['text'], ['email'], 'email', ['chat']],
            'text chosen, a step of chat and text' => [['text'], ['chatDirectMessage', 'text'], null, ['text']],
            'text chosen, a step of chat and text, text refused' => [['text'], ['chatDirectMessage', 'text'], 'text', ['chat']],
        ];
    }

    /**
     * @param  list<string>  $chosen  What the person chose.
     * @param  list<string>  $stepChannels  What the step names.
     * @param  ?string  $refused  The channel whose transport refuses the person.
     * @param  list<string>  $reached  The channels the step reached them on.
     */
    #[DataProvider('choicesAndSteps')]
    public function test_a_step_goes_on_what_the_person_chose_and_falls_back_only_where_nothing_they_chose_works(array $chosen, array $stepChannels, ?string $refused, array $reached): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat', 'carriesText']);
        $entry = $this->declareTextNotice(reason: ScriptedReason::class);
        [$sequence, $subject] = $this->paymentSequence([new SequenceStep(0, $entry->key, array_map(Channel::from(...), $stepChannels))]);
        $person = $this->reachableEverywhere($plugin);
        $this->choose($person, $entry, array_map(Channel::from(...), $chosen));
        if ($refused !== null) {
            $this->outbox->refused[] = $this->addressOn(Channel::from($refused), $person);
        }
        $this->receivers->people[$subject->value] = [$person];
        $this->start($sequence, $subject);

        $this->runSteps();

        $this->assertSame($reached, array_column($this->carried(), 0));
        $this->assertSame(['sent'], $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $subject->value));
    }

    public function test_a_notice_a_person_may_switch_off_goes_only_on_chosen_channels_the_step_names_and_never_falls_back(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat']);
        $entry = $this->declareNotification(canBeTurnedOff: true, reason: ScriptedReason::class);
        $named = new NotificationSequence('test.optionalReminders', ScriptedSequenceReceivers::class, [new SequenceStep(0, $entry->key, [Channel::ChatDirectMessage]), new SequenceStep(1, $entry->key, [Channel::Email, Channel::ChatDirectMessage])]);
        $this->declareSequence($named);
        $subject = $this->ids->next();
        $person = $this->knownPerson();
        $account = $this->tieChat($person, $plugin);
        $this->choose($person, $entry, [Channel::Email]);
        $this->outbox->refused[] = $this->emailOf($person);
        $this->receivers->people[$subject->value] = [$person];
        $this->start($named, $subject);

        $this->runSteps();
        $this->travel(1)->days();
        $this->runSteps();

        $this->assertSame([], $this->carried(), 'The first step names no channel they chose, and the second\'s chosen channel was refused: nothing went on chat ('.$account.').');
        $this->assertSame(['sent', 'sent'], $this->app->make(SequenceStepSends::class)->statesOf($named->key, $subject->value));
    }

    public function test_a_person_who_chose_one_channel_gets_a_widened_step_on_that_channel_alone(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat', 'carriesText']);
        $entry = $this->declareTextNotice(reason: ScriptedReason::class);
        [$sequence, $subject] = $this->paymentSequence([new SequenceStep(0, $entry->key, [Channel::Email]), new SequenceStep(3, $entry->key, [Channel::Email, Channel::ChatDirectMessage, Channel::Text])]);
        $person = $this->reachableEverywhere($plugin);
        $this->choose($person, $entry, [Channel::ChatDirectMessage]);
        $this->receivers->people[$subject->value] = [$person];
        $this->start($sequence, $subject);

        $this->runSteps();
        $this->travel(3)->days();
        $this->runSteps();

        $this->assertSame(['chat', 'chat'], array_column($this->carried(), 0), 'A step by email alone still reached them on chat, and the widened step on chat alone.');
    }

    public function test_a_stop_between_two_steps_that_name_text_leaves_the_second_on_email_alone(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat', 'carriesText']);
        $entry = $this->declareTextNotice(reason: ScriptedReason::class);
        [$sequence, $subject] = $this->paymentSequence([new SequenceStep(0, $entry->key, [Channel::Text, Channel::Email]), new SequenceStep(3, $entry->key, [Channel::Text, Channel::Email])]);
        $person = $this->reachableEverywhere($plugin);
        $this->receivers->people[$subject->value] = [$person];
        $this->start($sequence, $subject);

        $this->runSteps();
        $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): string => $this->app->make(TextReplies::class)->stop($this->addressOn(Channel::Text, $person)));
        $this->travel(3)->days();
        $this->runSteps();

        $this->assertEqualsCanonicalizing(['email', 'text', 'email'], array_column($this->carried(), 0));
        $this->assertSame('email', $this->carried()[2][0], 'After the stop the second step went by email alone.');
    }

    public function test_a_consent_withdrawn_between_two_steps_leaves_no_text_in_the_second(): void
    {
        $plugin = $this->transport(['carriesEmail', 'carriesChat', 'carriesText']);
        $entry = $this->declareTextNotice(reason: ScriptedReason::class);
        [$sequence, $subject] = $this->paymentSequence([new SequenceStep(0, $entry->key, [Channel::Text]), new SequenceStep(3, $entry->key, [Channel::Text])]);
        $person = $this->reachableEverywhere($plugin);
        $this->receivers->people[$subject->value] = [$person];
        $this->start($sequence, $subject);

        $this->runSteps();
        $book = $this->app->make(TextConsentRepository::class);
        $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => $book->withdraw($person, NotificationTextConsentEnding::Withdrawn));
        $this->travel(3)->days();
        $this->runSteps();

        $this->assertSame(['text', 'email'], array_column($this->carried(), 0), 'The second step names only text, which they may no longer be sent, so it fell back to email.');
    }

    public function test_a_step_claimed_by_a_run_at_work_is_left_to_it_and_taken_over_once_its_claim_lapses_telling_nobody_twice(): void
    {
        $this->transport();
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $person = $this->knownPerson();
        $this->receivers->people[$subject->value] = [$person];
        $this->start($sequence, $subject);
        $sends = $this->app->make(SequenceStepSends::class);
        $row = $this->waitingRowOf($sequence, $subject);
        $this->assertTrue($sends->claim($row['id'], CarbonImmutable::now()));
        // The run that claimed it sent the step, and died before it marked the step sent.
        $this->asJob(function () use ($row, $person): void {
            $this->app->make(SequenceStepChannels::class)->during($row['publicId'], [Channel::Email], fn (): null => $this->app->make(Notifier::class)->send('test.reminder', new NotificationTarget(Recipient::person($person), ['name' => $person->display_name]), $row['publicId']));
        });

        $this->runSteps();
        $whileClaimed = $sends->statesOf($sequence->key, $subject->value);
        $this->travel(SequenceStepSends::CLAIM_SECONDS + 1)->seconds();
        $this->runSteps();

        $this->assertSame(['waiting'], $whileClaimed, 'A run left the step another run had claimed.');
        $this->assertSame(['sent'], $sends->statesOf($sequence->key, $subject->value), 'Once the claim lapsed, a later run took the step over.');
        $this->assertCount(1, $this->carried(), 'The person was told once.');
    }

    public function test_a_run_sends_nothing_and_answers_null_while_another_run_holds_the_lock(): void
    {
        $this->transport();
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $this->receivers->people[$subject->value] = [$this->knownPerson()];
        $this->start($sequence, $subject);
        config(['database.connections.lockHolder' => [...DB::connection()->getConfig(), 'name' => 'lockHolder']]);
        $holder = DB::connection('lockHolder');
        $holder->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [Sequences::LOCK]);
        try {
            $answer = $this->actors->actingAs(FakeActorContext::job(SendDueSequenceSteps::key()), fn (): ?int => $this->app->make(Sequences::class)->sendDue(10));
        } finally {
            $holder->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [Sequences::LOCK]);
            DB::purge('lockHolder');
        }

        $this->assertNull($answer);
        $this->assertSame([], $this->carried());
        $this->assertSame(['waiting'], $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $subject->value));
    }

    public function test_a_step_whose_sequence_or_step_is_not_found_is_left_waiting_with_one_warning_and_goes_on_once_it_is_back(): void
    {
        $this->transport();
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email]), new SequenceStep(1, 'test.reminder', [Channel::Email])]);
        $person = $this->knownPerson();
        $this->receivers->people[$subject->value] = [$person];
        $this->start($sequence, $subject);
        $sends = $this->app->make(SequenceStepSends::class);
        $undeclared = $this->ids->next()->value;
        $this->assertTrue($sends->start('test.notDeclaredHere', $undeclared, CarbonImmutable::now()));
        $this->runSteps();
        $this->settings->set($sequence->settingName(), [$sequence->defaultSetting()[0]]);

        $this->travel(1)->days();
        $this->runSteps();
        $whileShort = $sends->statesOf($sequence->key, $subject->value);
        $this->settings->set($sequence->settingName(), $sequence->defaultSetting());
        $this->runSteps();

        $this->assertSame(['sent', 'waiting'], $whileShort, 'The step past those the setting holds waited.');
        $this->assertSame(['sent', 'sent'], $sends->statesOf($sequence->key, $subject->value), 'Once the step was back it went.');
        $this->assertSame(['waiting'], $sends->statesOf('test.notDeclaredHere', $undeclared), 'A step of a sequence this process does not declare waits.');
        $warnings = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === 'Steps of sequences were left waiting, their sequence or step not found'));
        $this->assertNotSame([], $warnings);
        $this->assertGreaterThanOrEqual(2, $warnings[1]['context']['steps'], 'One warning a run, with the count.');
    }

    public function test_a_step_that_throws_is_logged_and_left_for_the_next_run_and_the_run_goes_on(): void
    {
        $this->transport();
        [$sequence, $failing] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $other = $this->ids->next();
        $person = $this->knownPerson();
        $this->receivers->people[$failing->value] = [$person];
        $this->receivers->people[$other->value] = [$person];
        $this->receivers->throwing[] = $failing->value;
        $this->start($sequence, $failing);
        $this->start($sequence, $other);
        $sends = $this->app->make(SequenceStepSends::class);

        $this->runSteps();
        $afterFailure = [$sends->statesOf($sequence->key, $failing->value), $sends->statesOf($sequence->key, $other->value)];
        $this->receivers->throwing = [];
        $this->runSteps();

        $this->assertSame([['waiting'], ['sent']], $afterFailure, 'The step after the one that threw was sent.');
        $this->assertTrue($this->log->has('error', 'A step of a sequence failed, and waits for the next run'));
        $this->assertSame(['sent'], $sends->statesOf($sequence->key, $failing->value), 'Its claim was let go, so the next run sent it.');
    }

    public function test_stored_steps_that_fail_their_check_are_logged_and_their_steps_wait(): void
    {
        $this->transport();
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $this->receivers->people[$subject->value] = [$this->knownPerson()];
        $this->start($sequence, $subject);
        $this->settings->set($sequence->settingName(), [['afterDays' => 0, 'notification' => 'test.droppedByARelease', 'channels' => ['email']]]);

        $this->runSteps();

        $this->assertSame(['waiting'], $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $subject->value));
        $this->assertSame([], $this->carried());
        $this->assertTrue($this->log->has('error', 'The stored steps of a sequence fail their check, and its steps wait'));
    }

    public function test_decent_hours_whose_first_is_not_below_the_last_are_refused_each_against_the_other_as_stored(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $this->settings->set(TextSettings::DECENT_UNTIL, 21);
        $this->settings->set(TextSettings::DECENT_FROM, 9);

        $this->assertNull($checks->problem(TextSettings::DECENT_FROM, 20));
        $this->assertNotNull($checks->problem(TextSettings::DECENT_FROM, 21));
        $this->assertNotNull($checks->problem(TextSettings::DECENT_FROM, 22), 'A slip of one digit is refused, never read as a window across midnight.');
        $this->assertNull($checks->problem(TextSettings::DECENT_UNTIL, 10));
        $this->assertNotNull($checks->problem(TextSettings::DECENT_UNTIL, 9));
        $this->assertSame(TextSettings::DECENT_HOURS_LOCK, $checks->firstLockOf(TextSettings::DECENT_FROM));
        $this->assertSame(TextSettings::DECENT_HOURS_LOCK, $checks->firstLockOf(TextSettings::DECENT_UNTIL));
    }

    public function test_a_start_outside_a_transaction_is_refused(): void
    {
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);

        $this->expectException(\LogicException::class);
        $this->app->make(Sequences::class)->start($sequence->key, $subject);
    }

    public function test_a_message_of_a_step_left_waiting_is_marked_failed_once_its_reason_no_longer_holds(): void
    {
        $this->transport();
        [$sequence, $subject] = $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        $person = $this->knownPerson();
        $this->receivers->people[$subject->value] = [$person];
        $this->outbox->unavailable[$this->emailOf($person)] = 5;
        $this->start($sequence, $subject);

        $this->runSteps();
        $waiting = $this->channelStates($person);
        $this->reason->holds = false;
        $this->runSteps();

        $this->assertSame([['email', 'waiting']], $waiting);
        $this->assertSame([['email', 'failed']], $this->channelStates($person));
        $this->assertSame(['stopped'], $this->app->make(SequenceStepSends::class)->statesOf($sequence->key, $subject->value));
    }

    /**
     * Declare a sequence of steps of the payment problem, the D94 notice, about a new record.
     *
     * @param  list<SequenceStep>  $steps  The sequence's default steps.
     * @return array{0: NotificationSequence, 1: PublicId} The sequence, and the record it will be about.
     */
    private function paymentSequence(array $steps): array
    {
        $sequence = new NotificationSequence('test.paymentReminders', ScriptedSequenceReceivers::class, $steps);
        $this->declareSequence($sequence);

        return [$sequence, $this->ids->next()];
    }

    /**
     * A person who can be reached on every channel: an address of their own, a chat account at the
     * transport, and a consent to texts at their confirmed number.
     *
     * @param  InstalledPlugin  $plugin  The transport their chat account is at.
     */
    private function reachableEverywhere(InstalledPlugin $plugin): Person
    {
        $person = $this->knownPerson();
        $this->tieChat($person, $plugin);
        $this->consent($person, $this->phone($person));

        return $person;
    }

    /**
     * Record what a person chose for a notification, through the one writer of choices, as they would.
     *
     * @param  Person  $person  The person.
     * @param  NotificationEntry  $entry  The notification.
     * @param  list<Channel>  $channels  What they chose, in their order.
     */
    private function choose(Person $person, NotificationEntry $entry, array $channels): void
    {
        $book = $this->app->make(NotificationPreferenceRepository::class);
        $choice = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $book->change($person, $entry, $channels)));
        $this->assertNotInstanceOf(Refusal::class, $choice);
    }

    /**
     * Where a message to a person goes on a channel, as a transport is handed it.
     *
     * @param  Channel  $channel  The channel.
     * @param  Person  $person  The person.
     */
    private function addressOn(Channel $channel, Person $person): string
    {
        $address = $this->app->make(Destinations::class)->for($channel, Recipient::person($person))?->address;
        $this->assertNotNull($address);

        return $address;
    }

    /**
     * The row of the one step of a sequence about a record that waits.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  PublicId  $subject  The record.
     * @return array{id: int, publicId: string}
     */
    private function waitingRowOf(NotificationSequence $sequence, PublicId $subject): array
    {
        foreach ($this->app->make(SequenceStepSends::class)->waiting(CarbonImmutable::now(), 0, 100000) as $row) {
            if ($row['sequenceKey'] === $sequence->key && $row['subjectId'] === $subject->value) {
                return ['id' => $row['id'], 'publicId' => $row['publicId']];
            }
        }
        $this->fail('The step waits.');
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
            group: NotificationGroup::MembershipAndAccount,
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
     * Declare the reminder the steps send, where it is not declared yet, and a sequence of steps of it
     * anchored to a day of its record.
     *
     * @param  list<SequenceStep>  $steps  The sequence's default steps.
     */
    private function anchoredSequence(array $steps): NotificationSequence
    {
        if ($this->app->make(NotificationCatalogue::class)->find('test.reminder') === null) {
            $this->sequence([new SequenceStep(0, 'test.reminder', [Channel::Email])]);
        }
        $sequence = new NotificationSequence('test.anchored', ScriptedSequenceReceivers::class, $steps, anchored: true);
        $this->declareSequence($sequence);

        return $sequence;
    }

    /**
     * Declare a sequence, with its setting at its default steps.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     */
    private function declareSequence(NotificationSequence $sequence): void
    {
        $this->app->make(NotificationSequences::class)->declare($sequence, SettingGroup::Communications);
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
     * What the transports carried to the people this test's sequences tell, as the channel each went on
     * and where it went. The job sends every step due in the run's database, so a sequence another test
     * left running, such as a recovery case's, comes due as this test moves its clock and is carried too.
     *
     * @return list<array{0: string, 1: string}>
     */
    #[\Override]
    protected function carried(): array
    {
        $people = [];
        foreach ($this->receivers->people as $told) {
            foreach ($told as $person) {
                $people[] = $person->id;
            }
        }
        $sent = array_map(static fn (array $carried): string => $carried['message']->idempotencyKey, $this->outbox->carried);
        // A message's idempotency key is its row's public id (MessageDelivery).
        $ours = $sent === [] || $people === [] ? [] : DB::table('messages')->whereIn('public_id', $sent)->whereIn('person_id', $people)->pluck('public_id')->all();

        return array_values(array_map(
            static fn (array $carried): array => [$carried['message']->channel->value, (string) ($carried['message']->to->address ?? $carried['message']->to->destination)],
            array_filter($this->outbox->carried, static fn (array $carried): bool => in_array($carried['message']->idempotencyKey, $ours, true)),
        ));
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
