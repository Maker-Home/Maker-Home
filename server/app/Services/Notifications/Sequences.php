<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\NamedLock;
use App\Contracts\Notifications\NotificationReason;
use App\Contracts\Notifications\Notifier;
use App\Contracts\Notifications\SequenceReceivers;
use App\Contracts\SettingsReader;
use App\Enums\Notifications\Channel;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\NotificationSequences;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\SequenceStep;
use App\Support\Notifications\SequenceStepChannels;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Starts sequences and sends their steps as they come due (docs/design.md NTF-4, PAY-23, decision 31).
 *
 * A part starts a sequence about one of its records with {@see start()}, in the transaction that changes
 * the record, and a sequence anchored to a day of its record with that day as well, as the moment it begins, so a change rolled back starts nothing; a start outside any transaction throws, since a
 * crash between the change's commit and the start would leave a record whose sequence never starts. A
 * sequence started for a record already is not started again. {@see sendDue()}, which the scheduled job
 * runs every ten minutes, sends each step that is due: the step's day after the start, or before the anchor,
 * has come ({@see SequenceStep::dueAt()}), and for
 * a step that may go by text, the decent hours too (NTF-7). Before it sends, it asks the reason check its notification names of each recipient the
 * sequence's receivers give now: the step goes to those it still holds for, and where it holds for none,
 * or the record is gone, the step is not sent and the sequence stops there; a message of the step left
 * waiting for a recipient its reason no longer holds for is marked failed, so it waits for nothing. A
 * step goes to each recipient on the channels the one decider of channels sends a step on together
 * ({@see ChannelChoice::sentTogether()}), each falling back as that decider rules, so a later step with
 * more channels reaches further (PAY-23) and a step is never silent for a person the system can reach:
 * what the person chose, a chat account they have, a consent to texts, and the decent hours of texts
 * all still count.
 *
 * A step due before the anchor whose moment had passed already when the sequence started is passed over:
 * marked sent with nothing sent and the next step written, as a reminder set for a moment gone is not fired.
 *
 * Each step is claimed before it is sent, so it is sent once, and its messages are sent for the step's
 * own origin, so a step sent again by a run that took it over tells nobody twice. A message a transport
 * cannot take now leaves the step for the next run. One run at a time: a run that finds another at work
 * ends at once.
 *
 * A run never ends a sequence it cannot read. A step whose sequence this process does not declare, or
 * whose number is past the steps its setting holds now, is left waiting, so it goes on once the code or
 * the steps are back; the run logs one warning with how many it left so. A sequence whose stored steps
 * fail their check, as one naming a notification a release dropped does, has its steps left waiting
 * too, and the run logs it once as an error. A step that throws is logged as an error with its context
 * and its claim let go, and the run goes on to the next.
 */
final readonly class Sequences
{
    /** The name of the lock a run holds while it sends. */
    public const string LOCK = 'notifications.sequenceSteps';

    /** How many waiting steps are read at once. */
    private const int BATCH = 200;

    /**
     * @param  NotificationSequences  $sequences  The sequences.
     * @param  NotificationCatalogue  $catalogue  The notifications the steps send.
     * @param  SequenceStepSends  $sends  The claims of the steps.
     * @param  Notifier  $notifier  Sends a step.
     * @param  SequenceStepChannels  $stepChannels  Names a step's channels while it is sent.
     * @param  ChannelChoice  $choice  The channels of a step a recipient may be sent it on.
     * @param  TextHours  $hours  Whether a text may be sent now.
     * @param  SettingsReader  $settings  The steps of each sequence.
     * @param  Container  $container  Makes a sequence's receivers and a notification's reason check.
     * @param  NamedLock  $locks  The lock a run holds.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  ConnectionResolverInterface  $connections  Whether a start is made inside a transaction. Its default connection is asked at each call.
     * @param  MessageDelivery  $delivery  Settles a message of a step left waiting for nothing.
     */
    public function __construct(
        private NotificationSequences $sequences,
        private NotificationCatalogue $catalogue,
        private SequenceStepSends $sends,
        private Notifier $notifier,
        private SequenceStepChannels $stepChannels,
        private ChannelChoice $choice,
        private TextHours $hours,
        private SettingsReader $settings,
        private Container $container,
        private NamedLock $locks,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private ConnectionResolverInterface $connections,
        private MessageDelivery $delivery,
    ) {}

    /**
     * Start a sequence about one record, now.
     *
     * @param  string  $key  The sequence's key.
     * @param  PublicId  $subjectId  The public id of the record it is about.
     * @param  ?\DateTimeInterface  $anchorAt  For a sequence anchored to a day of its record, the moment that day
     *                                         begins; null for any other.
     * @return bool Whether it was started now: false where it was started for the record already.
     *
     * @throws \LogicException When no sequence has the key, no transaction is open (a start is made in the
     *                         transaction that changes the record it is about), or an anchored sequence is
     *                         given no anchor, or another is given one.
     */
    public function start(string $key, PublicId $subjectId, ?\DateTimeInterface $anchorAt = null): bool
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException("The sequence {$key} is started in the transaction that changes the record it is about.");
        }
        $sequence = $this->sequences->find($key) ?? throw new \LogicException("No sequence has the key {$key}.");
        if ($sequence->anchored !== ($anchorAt !== null)) {
            throw new \LogicException($sequence->anchored ? "The sequence {$key} is started with the day it is anchored to." : "The sequence {$key} is anchored to no day.");
        }
        $started = $this->sends->start($key, $subjectId->value, $this->clock->now(), $anchorAt);
        $this->log->info($started ? 'Sequence started' : 'Sequence started already', ['sequenceKey' => $key, 'subjectId' => $subjectId->value]);

        return $started;
    }

    /**
     * When the next step still to be sent of some sequences about each of some records is due, by the
     * steps their settings hold now: the soonest of them for each record, read for them all at once. A
     * step whose sequence this process does not declare, or whose number is past the steps its setting
     * holds, is passed over, as a run leaves it waiting.
     *
     * @param  list<string>  $sequenceKeys  The sequences.
     * @param  list<string>  $subjectIds  The public ids of the records.
     * @return array<string, CarbonImmutable> By each record's public id; one with no step to come is left out.
     */
    public function nextDueOf(array $sequenceKeys, array $subjectIds): array
    {
        $steps = [];
        $due = [];
        foreach ($this->sends->unsentOf($sequenceKeys, $subjectIds) as $row) {
            $sequence = $this->sequences->find($row['sequenceKey']);
            if ($sequence === null) {
                continue;
            }
            $steps[$sequence->key] ??= $this->sequences->stepsOf($sequence, $this->settings);
            $step = $steps[$sequence->key][$row['step']] ?? null;
            if ($step === null) {
                continue;
            }
            $on = $step->dueAt($row['startedAt'], $row['anchorAt']);
            if (! isset($due[$row['subjectId']]) || $on < $due[$row['subjectId']]) {
                $due[$row['subjectId']] = $on;
            }
        }

        return $due;
    }

    /**
     * Send the steps that are due, up to a number of them.
     *
     * @param  int  $most  The most steps to send or stop in this run.
     * @return ?int How many were sent or stopped; null when another run was at work.
     *
     * @throws \LogicException When a transaction is open, which the notifier refuses.
     */
    public function sendDue(int $most): ?int
    {
        if (! $this->locks->acquireForSession(self::LOCK, 0)) {
            return null;
        }
        try {
            $steps = $this->readableSteps();
            $done = 0;
            $after = 0;
            $unknown = 0;
            do {
                $batch = $this->sends->waiting($this->clock->now(), $after, self::BATCH);
                foreach ($batch as $row) {
                    $after = $row['id'];
                    if ($done >= $most) {
                        break 2;
                    }
                    $sequence = $this->sequences->find($row['sequenceKey']);
                    $readable = $steps[$row['sequenceKey']] ?? null;
                    if ($sequence !== null && $readable === null) {
                        // Its stored steps fail their check, which was logged once for the run.
                        continue;
                    }
                    if ($sequence === null || ! isset($readable[$row['step']])) {
                        $unknown++;

                        continue;
                    }
                    if ($this->workGuarded($sequence, $readable, $row)) {
                        $done++;
                    }
                }
            } while (count($batch) === self::BATCH);
            if ($unknown > 0) {
                $this->log->warning('Steps of sequences were left waiting, their sequence or step not found', ['steps' => $unknown]);
            }

            return $done;
        } finally {
            $this->locks->releaseForSession(self::LOCK);
        }
    }

    /**
     * The steps of each sequence declared, as their settings hold them now, by key: null for a sequence
     * whose stored steps fail their check, which is logged as an error once, so its steps wait and the
     * run goes on.
     *
     * @return array<string, ?list<SequenceStep>>
     */
    private function readableSteps(): array
    {
        $steps = [];
        foreach ($this->sequences->all() as $sequence) {
            $problem = $this->sequences->problem($this->settings->structured($sequence->settingName()), $sequence->anchored);
            if ($problem !== null) {
                $this->log->error('The stored steps of a sequence fail their check, and its steps wait', ['sequenceKey' => $sequence->key, 'problem' => $problem]);
                $steps[$sequence->key] = null;

                continue;
            }
            $steps[$sequence->key] = $this->sequences->stepsOf($sequence, $this->settings);
        }

        return $steps;
    }

    /**
     * Send or stop one waiting step, where it is due; a step that throws is logged as an error and its
     * claim let go, so one step never ends the run.
     *
     * @param  NotificationSequence  $sequence  Its sequence.
     * @param  list<SequenceStep>  $steps  The sequence's steps as stored now, which hold the step.
     * @param  array{id: int, publicId: string, sequenceKey: string, subjectId: string, step: int, startedAt: CarbonImmutable, anchorAt: ?CarbonImmutable}  $row  The step.
     * @return bool Whether it was sent or stopped.
     */
    private function workGuarded(NotificationSequence $sequence, array $steps, array $row): bool
    {
        try {
            return $this->work($sequence, $steps, $row);
        } catch (\Throwable $failure) {
            $this->sends->release($row['id']);
            $this->log->error('A step of a sequence failed, and waits for the next run', [
                'sequenceKey' => $row['sequenceKey'],
                'subjectId' => $row['subjectId'],
                'step' => $row['step'],
                'exception' => $failure::class,
                'error' => $failure->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Send or stop one waiting step, where it is due.
     *
     * @param  NotificationSequence  $sequence  Its sequence.
     * @param  list<SequenceStep>  $steps  The sequence's steps as stored now, which hold the step.
     * @param  array{id: int, publicId: string, sequenceKey: string, subjectId: string, step: int, startedAt: CarbonImmutable, anchorAt: ?CarbonImmutable}  $row  The step.
     * @return bool Whether it was sent or stopped.
     */
    private function work(NotificationSequence $sequence, array $steps, array $row): bool
    {
        $now = $this->clock->now();
        $context = ['sequenceKey' => $row['sequenceKey'], 'subjectId' => $row['subjectId'], 'step' => $row['step']];
        $step = $steps[$row['step']];
        $dueAt = $step->dueAt($row['startedAt'], $row['anchorAt']);
        if ($step->isBefore() && $dueAt < $row['startedAt']) {
            if (! $this->sends->claim($row['id'], $now)) {
                return false;
            }
            $this->sends->sent($row, $row['id'], $now, isset($steps[$row['step'] + 1]));
            $this->log->info('A step of a sequence due before its sequence started is passed over', $context);

            return true;
        }
        if ($dueAt > CarbonImmutable::instance($now)
            || (in_array(Channel::Text, $step->channels, true) && ! $this->hours->decentNow())
            || ! $this->sends->claim($row['id'], $now)) {
            return false;
        }
        $targets = $this->holding($sequence, $step, $row);
        if ($targets === []) {
            $this->sends->stopped($row['id'], $now);
            $this->log->info('A step of a sequence is not sent, its reason no longer holding, and the sequence stops', $context);

            return true;
        }
        $entry = $this->catalogue->find($step->notificationKey);
        $waiting = false;
        foreach ($targets as $target) {
            $channels = $entry === null ? [] : $this->stepChannels->during($row['publicId'], $step->channels, fn (): array => $this->choice->sentTogether($entry, $target, $row['publicId']));
            foreach ($channels as $channel) {
                try {
                    $this->stepChannels->during($row['publicId'], $step->channels, fn (): null => $this->notifier->send($step->notificationKey, $target, $row['publicId']), $channel);
                } catch (MessageNotYetSent) {
                    $waiting = true;
                }
            }
        }
        if ($waiting) {
            $this->sends->release($row['id']);
            $this->log->warning('A step of a sequence waits for a transport that could not take it now', $context);

            return false;
        }
        $this->sends->sent($row, $row['id'], $this->clock->now(), isset($steps[$row['step'] + 1]));
        $this->log->info('A step of a sequence was sent', $context);

        return true;
    }

    /**
     * The recipients a step goes to now: those its sequence's receivers give for its record, of whom its
     * notification's reason still holds. A message of the step left waiting for a recipient it no longer
     * holds for is marked failed, so it waits for nothing.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  SequenceStep  $step  The step.
     * @param  array{publicId: string, subjectId: string}  $row  The step's row.
     * @return list<NotificationTarget>
     *
     * @throws \LogicException When the sequence's receivers or the notification's reason check is not of
     *                         its contract, or the notification is not declared, which the check of the
     *                         steps prevents.
     */
    private function holding(NotificationSequence $sequence, SequenceStep $step, array $row): array
    {
        $entry = $this->catalogue->find($step->notificationKey) ?? throw new \LogicException("No notification has the key {$step->notificationKey}.");
        $reason = $entry->reason === null ? null : $this->container->make($entry->reason);
        if (! $reason instanceof NotificationReason) {
            throw new \LogicException("The notification {$entry->key} of a sequence's step names a check that its reason still holds.");
        }
        $receivers = $this->container->make($sequence->receivers);
        if (! $receivers instanceof SequenceReceivers) {
            throw new \LogicException("The receivers of the sequence {$sequence->key} are sequence receivers.");
        }
        $subjectId = PublicId::fromText($row['subjectId']);
        if (! $subjectId instanceof PublicId) {
            return [];
        }

        $holding = [];
        foreach ($receivers->getTargets($sequence, $subjectId) as $target) {
            if ($reason->isStillValid($entry, $target)) {
                $holding[] = $target;

                continue;
            }
            $this->delivery->settleWaiting($row['publicId'], $entry, $target->recipient, []);
        }

        return $holding;
    }
}
