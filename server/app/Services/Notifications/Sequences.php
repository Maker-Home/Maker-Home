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
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Starts sequences and sends their steps as they come due (docs/design.md NTF-4, PAY-23, decision 31).
 *
 * A part starts a sequence about one of its records with {@see start()}, in the transaction that changes
 * the record, so a change rolled back starts nothing; a sequence started for a record already is not
 * started again. {@see sendDue()}, which the scheduled job runs every ten minutes, sends each step that is
 * due: the step's day after the start has come, and for a step that may go by text, the decent hours too
 * (NTF-7). Before it sends, it asks the reason check its notification names of each recipient the
 * sequence's receivers give now: the step goes to those it still holds for, and where it holds for none,
 * or the record is gone, the step is not sent and the sequence stops there. A step goes to each recipient
 * on every one of its channels that the one decider of channels allows them, so a later step with more
 * channels reaches further (PAY-23): what the person chose, a chat account they have, a consent to texts,
 * and the decent hours of texts all still count.
 *
 * Each step is claimed before it is sent, so it is sent once, and its messages are sent for the step's
 * own origin, so a step sent again by a run that took it over tells nobody twice. A message a transport
 * cannot take now leaves the step for the next run. One run at a time: a run that finds another at work
 * ends at once.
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
    ) {}

    /**
     * Start a sequence about one record, now.
     *
     * @param  string  $key  The sequence's key.
     * @param  PublicId  $subjectId  The public id of the record it is about.
     * @return bool Whether it was started now: false where it was started for the record already.
     *
     * @throws \LogicException When no sequence has the key.
     */
    public function start(string $key, PublicId $subjectId): bool
    {
        if ($this->sequences->find($key) === null) {
            throw new \LogicException("No sequence has the key {$key}.");
        }
        $started = $this->sends->start($key, $subjectId->value, $this->clock->now());
        $this->log->info($started ? 'Sequence started' : 'Sequence started already', ['sequenceKey' => $key, 'subjectId' => $subjectId->value]);

        return $started;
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
        if (! $this->locks->takeForSession(self::LOCK, 0)) {
            return null;
        }
        try {
            $done = 0;
            $after = 0;
            do {
                $batch = $this->sends->waiting($this->clock->now(), $after, self::BATCH);
                foreach ($batch as $row) {
                    $after = $row['id'];
                    if ($done >= $most) {
                        break 2;
                    }
                    if ($this->work($row)) {
                        $done++;
                    }
                }
            } while (count($batch) === self::BATCH);

            return $done;
        } finally {
            $this->locks->releaseSession(self::LOCK);
        }
    }

    /**
     * Send or stop one waiting step, where it is due.
     *
     * @param  array{id: int, publicId: string, sequenceKey: string, subjectId: string, step: int, startedAt: CarbonImmutable}  $row  The step.
     * @return bool Whether it was sent or stopped.
     */
    private function work(array $row): bool
    {
        $now = $this->clock->now();
        $context = ['sequenceKey' => $row['sequenceKey'], 'subjectId' => $row['subjectId'], 'step' => $row['step']];
        $sequence = $this->sequences->find($row['sequenceKey']);
        $steps = $sequence === null ? [] : $this->sequences->stepsOf($sequence, $this->settings);
        $step = $steps[$row['step']] ?? null;
        if ($sequence === null || $step === null) {
            // The sequence is no longer declared, or its steps were changed to fewer: it has nothing more to send.
            if ($this->sends->claim($row['id'], $now)) {
                $this->sends->stopped($row['id'], $now);
                $this->log->info('A sequence ended with no step left to send', $context);

                return true;
            }

            return false;
        }
        if ($row['startedAt']->addDays($step->afterDays) > CarbonImmutable::instance($now)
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
            $channels = $entry === null ? [] : $this->stepChannels->during($row['publicId'], $step->channels, fn (): array => $this->choice->allowed($entry, $target, $row['publicId']));
            foreach ($channels as $channel) {
                try {
                    $this->stepChannels->during($row['publicId'], [$channel], fn (): null => $this->notifier->send($step->notificationKey, $target, $row['publicId']));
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
     * notification's reason still holds.
     *
     * @param  NotificationSequence  $sequence  The sequence.
     * @param  SequenceStep  $step  The step.
     * @param  array{subjectId: string}  $row  The step's row.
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

        return array_values(array_filter($receivers->targets($sequence, $subjectId), static fn (NotificationTarget $target): bool => $reason->stillHolds($entry, $target)));
    }
}
