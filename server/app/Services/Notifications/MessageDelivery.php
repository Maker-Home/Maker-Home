<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\MessageRecipient;
use App\Contracts\Capabilities\OutgoingMessage;
use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Models\Notifications\Message;
use App\Notifications\Notifications\CatalogueNotification;
use App\Services\JobQueue\QueuePayloads;
use App\Services\Tasks\Details\SystemFaults;
use App\Support\Notifications\Destination;
use App\Support\Notifications\KeptContent;
use App\Support\Notifications\MessageNotYetSent;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\WordingRenderer;
use App\Support\Refusal;
use App\Support\System\AlertHandler;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Notifications\Dispatcher;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends one notification on one channel (docs/design.md MSG-1, MSG-8, NTF-6, NTF-7, SLK-11, R42): what
 * every channel class does.
 *
 * The message is recorded first, waiting, with its plain parameters; its public id is the idempotency
 * key the transport is given. It is handed over once (R101): under a lock of its own, taken without
 * waiting, the message is read again and handed over only while it still waits, and what the transport
 * answered is written to the record before the lock is let go. The record is the one home of whether it
 * was handed over and of the outside system's id for it. A run that finds the lock held leaves the message
 * to the run that holds it, and is tried again. A message recorded already for the same cause, notification, recipient and channel
 * that a transport took is not sent again; one that failed is not tried again, and the next channel is.
 * A message alike in every way to one the same address had today is a repeat, and is not sent at all,
 * but for a link a person asked for on the sign-in pages, which answers their own press and carries a
 * new link each time (SEC-20), a link that works for days among them, and for a message a person wrote,
 * which is sent each time it is written (NTF-7); a destination is not an address a person reads, and is posted each cause once, as the parts that
 * post there send it (a task list's new items each have one).
 * Every message carries its values whole, to an address known to be the person's and to one not known
 * alike; a test send carries only made-up values, and keeps them. The wording is filled in for the transport, and filled in a
 * second time for the record from the same values with each secret one written as its name, so what the
 * record keeps of the message holds no secret, and the message as it went is never stored or logged. The record keeps what caused the message, its
 * origin, so the messages of one cause are read by it (MSG-8). A notice that may be answered, handed to a
 * transport that receives replies, carries a reply token, 128 random bits kept only as a fingerprint on the
 * record once the transport took it (EVT-46, SEC-32).
 *
 * A channel no transport on carries is never offered ({@see ChannelChoice}, NTF-6), so nothing is recorded
 * for it. When a transport refuses the recipient, or none carries the channel by the time it is handed over,
 * the message is marked failed and the notification is handed to the next channel allowed. When the transport cannot take it now, the
 * message is left waiting and {@see MessageNotYetSent} is thrown, so the job it is sent in is tried again
 * and hands it over again under the same key (SLK-11). On the last try of the job it is sent in
 * ({@see QueuedJobTries}), or once the task list's retries would have run out, it is marked failed and falls
 * back instead, so a message first recorded on that try, as a fallback is, never waits for a try that
 * does not come. A message whose sender hands the same cause over again on a schedule, as a task list's
 * posts are, is never given up by its age: it waits for that sender's next run. A test send, and a link
 * asked for on the sign-in pages, which is worth nothing by the time a retry comes, are marked failed at
 * once. A link that works for days (an undo, the confirming of an address for messages) is tried again
 * instead (R249), when the transport cannot take it now and when no transport carries its channel alike:
 * since its secret is in the message alone, the message is marked failed and the job that sends it is
 * tried again, and makes a new link. Such a link given up on its last try is logged as an error, so an
 * alert says that its owner was never told.
 *
 * A message left waiting never waits for nothing (MSG-8): when a notification is sent again for the same
 * cause, a message of it waiting on a channel it will no longer go on, as a text after a reply that said
 * stop or once the decent hours have passed, or one whose address is gone, is marked failed under its
 * lock, and the notification goes on the channels it may still use ({@see settleWaiting()}). The sender
 * of a sequence's steps asks the same for a recipient a step's reason no longer holds for.
 */
final readonly class MessageDelivery
{
    /** The front of the name of the lock a message is handed over under, before its public id. */
    public const string LOCK = 'message.handOver.';

    /** How many random bytes a reply token has: 128 bits. */
    private const int REPLY_TOKEN_BYTES = 16;

    /**
     * @param  Destinations  $destinations  Where it goes.
     * @param  MessageRecords  $records  The record of messages.
     * @param  MessageTransports  $transports  The transport that carries it.
     * @param  NotificationWordings  $wordings  The wording.
     * @param  WordingRenderer  $renderer  Fills the wording in.
     * @param  Dispatcher  $notifications  Sends the notification on the next channel.
     * @param  ClockInterface  $clock  How long a message has waited.
     * @param  LoggerInterface  $log  The log.
     * @param  NamedLock  $locks  The lock a message is handed over under.
     * @param  QueuedJobTries  $tries  Whether the job it is sent in has a try left.
     * @param  RandomSource  $random  The reply token of a notice that may be answered.
     */
    public function __construct(
        private Destinations $destinations,
        private MessageRecords $records,
        private MessageTransports $transports,
        private NotificationWordings $wordings,
        private WordingRenderer $renderer,
        private Dispatcher $notifications,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private NamedLock $locks,
        private QueuedJobTries $tries,
        private RandomSource $random,
    ) {}

    /**
     * Send it on the channel, and on the next one when this fails.
     *
     * @param  Channel  $channel  The channel.
     * @param  Recipient  $recipient  Who it goes to.
     * @param  CatalogueNotification  $notification  The notification.
     *
     * @throws \JsonException When a parameter cannot be written as JSON.
     * @throws MessageNotYetSent When the transport cannot take it now and it is left waiting.
     */
    public function deliver(Channel $channel, Recipient $recipient, CatalogueNotification $notification): void
    {
        $entry = $notification->entry;
        $destination = $this->destinations->for($channel, $recipient);
        if (! $notification->isTest) {
            $kept = array_values(array_filter($notification->allowedChannels(), static fn (Channel $allowed): bool => $allowed !== $channel));
            $this->settleWaiting($notification->origin, $entry, $recipient, $destination === null ? $kept : [...$kept, $channel]);
        }
        if ($destination === null) {
            $this->fallBack($channel, $recipient, $notification);

            return;
        }
        $values = $notification->target->values();
        $recorded = $entry->recordedParameters($notification->target);
        $dedupeKey = self::dedupeKey($notification->origin, $entry->key, $recipient, $channel);
        $message = $this->records->findByDedupe($dedupeKey);
        if ($message === null) {
            if (! $notification->isTest && ! $entry->askedFor && ! $entry->sentEachTime && $destination->address !== null && $this->records->sentAlikeToday($entry->key, $destination, $recorded)) {
                $this->log->info('A repeat of a message sent today is not sent', ['notificationKey' => $entry->key, 'channel' => $channel->value, 'personId' => $recipient->person?->public_id]);

                return;
            }
            $message = $this->records->record($entry->key, $recipient, $channel, $destination, $recorded, $dedupeKey, $notification->isTest, origin: $notification->origin);
        }
        if ($message->state === MessageState::Failed) {
            $this->fallBack($channel, $recipient, $notification);

            return;
        }
        if ($message->state !== MessageState::Waiting) {
            return;
        }
        $lock = self::LOCK.$message->public_id;
        if (! $this->locks->acquireForSession($lock, 0)) {
            $this->log->info('Another run is handing the message over', ['messageId' => $message->public_id, 'notificationKey' => $entry->key, 'channel' => $channel->value]);
            if ($notification->isTest || self::failsAtOnce($entry)) {
                return;
            }
            throw new MessageNotYetSent('Another run is handing the message over.');
        }
        try {
            $this->handOver($message, $channel, $recipient, $notification, $destination, $values);
        } finally {
            $this->locks->releaseForSession($lock);
        }
    }

    /**
     * Hand a message over, under its lock: read it again, and hand it to the transport only while it still
     * waits.
     *
     * @param  Message  $message  The message, as it was read before the lock.
     * @param  Channel  $channel  The channel.
     * @param  Recipient  $recipient  Who it goes to.
     * @param  CatalogueNotification  $notification  The notification.
     * @param  Destination  $destination  Where it goes.
     * @param  array<string, string>  $values  The values it is filled with.
     *
     * @throws MessageNotYetSent When the transport cannot take it now and it is left waiting.
     */
    private function handOver(Message $message, Channel $channel, Recipient $recipient, CatalogueNotification $notification, Destination $destination, #[\SensitiveParameter] array $values): void
    {
        $entry = $notification->entry;
        $message = $this->records->find($message->public_id) ?? $message;
        if ($message->state !== MessageState::Waiting) {
            return;
        }
        $context = ['messageId' => $message->public_id, 'notificationKey' => $entry->key, 'channel' => $channel->value];
        $handed = $this->transports->for($channel, $destination);
        if ($handed === null) {
            $this->records->markFailed($message, null);
            if ($this->triedAgain($message, $notification)) {
                $this->log->warning('No transport carries a link now; the link is never handed over, and the job that sends it makes a new one when it is tried again', $context);

                throw new MessageNotYetSent('No transport carries the message now.');
            }
            $this->logFailed('No transport carries the message', $context, $notification, true);
            $this->fallBack($channel, $recipient, $notification);

            return;
        }
        $wording = $entry->carrying($this->wordings->wordingOf($entry, $channel->carries()));
        $rendered = $this->renderer->render($wording, $values);
        // What the record keeps is the same wording filled in again, every secret value as its name (MSG-8).
        $kept = KeptContent::of($this->renderer->render($wording, $entry->forRecord($values)));
        // A notice that may be answered carries a reply token through a transport that receives replies (EVT-46).
        $replyToken = $entry->takesReplies && ! $notification->isTest && $handed->plugin->can(MessageTransportAbility::ReceivesReplies)
            ? rtrim(strtr(base64_encode($this->random->bytes(self::REPLY_TOKEN_BYTES)), '+/', '-_'), '=')
            : null;
        $sent = $handed->transport->send(new OutgoingMessage(
            $message->public_id,
            $channel->carriedAs(),
            self::recipientOf($destination),
            $rendered->subject,
            $rendered->text,
            $rendered->html,
            replyToken: $replyToken,
        ));
        $recordId = (int) $handed->plugin->recordId;
        if ($sent instanceof Refusal) {
            $context = [...$context, 'pluginId' => $handed->plugin->id->value, 'code' => $sent->code->value];
            if ($sent->code === RefusalCode::Unavailable && ! $notification->isTest && ! self::failsAtOnce($entry) && ! $this->givenUp($message, $entry)) {
                if ($entry->lastingLink) {
                    $this->records->markFailed($message, $recordId, $kept);
                    $this->log->warning('A transport could not take a link now; the link is never handed over, and the job that sends it makes a new one when it is tried again', $context);
                } else {
                    $this->log->warning('A transport could not take the message now; it waits to be tried again', $context);
                }
                throw new MessageNotYetSent('A transport could not take the message now.');
            }
            $this->records->markFailed($message, $recordId, $kept);
            // What the transport said for the developer, which holds no secret (LOG-3).
            $this->logFailed('A transport refused the message', [...$context, 'why' => $sent->devMessage], $notification, $sent->code === RefusalCode::Unavailable);
            $this->fallBack($channel, $recipient, $notification);

            return;
        }
        $this->records->markSent($message, $recordId, $sent, $kept, $replyToken);
        $this->log->info('Message sent', [...$context, 'pluginId' => $handed->plugin->id->value]);
    }

    /**
     * Mark failed each message of one cause and notification to one recipient that waits on a channel it
     * will no longer go on, so it does not show as waiting for good (MSG-8). Each is marked under the lock
     * it is handed over under, and only while it still waits; one another run is handing over now is left
     * to that run.
     *
     * @param  string  $origin  The public id of what caused it.
     * @param  NotificationEntry  $entry  The notification.
     * @param  Recipient  $recipient  Who it goes to.
     * @param  list<Channel>  $kept  The channels it may still go on, whose waiting messages are left as they are.
     * @return int How many were marked failed.
     */
    public function settleWaiting(string $origin, NotificationEntry $entry, Recipient $recipient, array $kept): int
    {
        $keys = [];
        foreach (Channel::cases() as $channel) {
            if (! in_array($channel, $kept, true)) {
                $keys[] = self::dedupeKey($origin, $entry->key, $recipient, $channel);
            }
        }
        $settled = 0;
        foreach ($this->records->findManyByDedupe($keys) as $waiting) {
            if ($waiting->state !== MessageState::Waiting) {
                continue;
            }
            $lock = self::LOCK.$waiting->public_id;
            if (! $this->locks->acquireForSession($lock, 0)) {
                continue;
            }
            try {
                $message = $this->records->find($waiting->public_id);
                if ($message !== null && $message->state === MessageState::Waiting) {
                    $this->records->markFailed($message, null);
                    $this->log->info('A message waiting on a channel it will no longer go on was marked failed', ['messageId' => $message->public_id, 'notificationKey' => $entry->key, 'channel' => $message->channel->value]);
                    $settled++;
                }
            } finally {
                $this->locks->releaseForSession($lock);
            }
        }

        return $settled;
    }

    /**
     * The fingerprint of one message: what caused it, the notification, the recipient and the channel.
     *
     * @param  string  $origin  The public id of what caused it.
     * @param  string  $notificationKey  The notification.
     * @param  Recipient  $recipient  Who it goes to.
     * @param  Channel  $channel  The channel.
     */
    public static function dedupeKey(string $origin, string $notificationKey, Recipient $recipient, Channel $channel): string
    {
        return hash('sha256', implode("\n", [$origin, $notificationKey, $recipient->identity(), $channel->value]));
    }

    /**
     * Whether a message that cannot be handed over now is given up instead of left waiting for nobody: the
     * job it is sent in is on its last try, or it has waited as long as the task list goes on retrying a job.
     * A message whose sender hands the same cause over again on a schedule is waited for by that
     * schedule, not by the task list, so its age never gives it up.
     *
     * @param  Message  $message  The message, waiting.
     * @param  NotificationEntry  $entry  Its notification.
     */
    private function givenUp(Message $message, NotificationEntry $entry): bool
    {
        if ($this->tries->onLastTry()) {
            return true;
        }
        if ($entry->handedAgainOnSchedule) {
            return false;
        }
        $waited = CarbonImmutable::instance($this->clock->now())->getTimestamp() - $message->created_at->getTimestamp();

        return $waited >= array_sum(QueuePayloads::BACKOFF_SECONDS);
    }

    /**
     * Whether a link that works for days, which no transport carries now, is left for its job to try
     * again: not a test send, and not given up.
     *
     * @param  Message  $message  The message, waiting.
     * @param  CatalogueNotification  $notification  The notification.
     */
    private function triedAgain(Message $message, CatalogueNotification $notification): bool
    {
        return $notification->entry->lastingLink && ! $notification->isTest && ! $this->givenUp($message, $notification->entry);
    }

    /**
     * Log a message marked failed for good: an error for a link that works for days given up after its
     * tries, whose owner is then never told; a warning for any other.
     *
     * @param  string  $what  What happened.
     * @param  array<string, string>  $context  The message's context.
     * @param  CatalogueNotification  $notification  The notification.
     * @param  bool  $couldNotTake  Whether it failed because nothing could take it now, and not because a transport refused the recipient.
     */
    private function logFailed(string $what, array $context, CatalogueNotification $notification, bool $couldNotTake): void
    {
        if ($couldNotTake && $notification->entry->lastingLink && ! $notification->isTest) {
            $this->log->error($what.'; a link that works for days was given up and never handed over', [...$context, AlertHandler::ABOUT => 'notification '.$notification->entry->key]);

            return;
        }
        $this->log->warning($what, $context);
    }

    /**
     * Whether a message that cannot be handed over now fails at once: a link a person asked for that is
     * worth nothing by the time a retry comes. A link that works for days is tried again.
     *
     * @param  NotificationEntry  $entry  Its notification.
     */
    private static function failsAtOnce(NotificationEntry $entry): bool
    {
        return $entry->askedFor && ! $entry->lastingLink;
    }

    /**
     * Hand the notification to the next channel allowed, if there is one.
     *
     * @param  Channel  $failed  The channel that failed.
     * @param  Recipient  $recipient  Who it goes to.
     * @param  CatalogueNotification  $notification  The notification.
     */
    private function fallBack(Channel $failed, Recipient $recipient, CatalogueNotification $notification): void
    {
        $next = $notification->channelAfter($failed);
        if ($next === null) {
            if ($notification->isTest) {
                return;
            }
            if ($recipient->destination !== null) {
                // An admin channel's post that is not sent is lost for good, and nothing else says so there.
                // A post its sender hands over on a schedule, as a task list's are, is no item of the system
                // faults task list: posting it there would be refused at the same destination and log again.
                $this->log->error('A post to a destination failed and is not sent again', [
                    'notificationKey' => $notification->entry->key,
                    'channel' => $failed->value,
                    AlertHandler::ABOUT => 'notification '.$notification->entry->key,
                    ...($notification->entry->handedAgainOnSchedule ? [SystemFaults::NOT_AN_ITEM => true] : []),
                ]);

                return;
            }
            $this->log->warning('No channel reached the recipient', ['notificationKey' => $notification->entry->key, 'channel' => $failed->value, 'personId' => $recipient->person?->public_id]);

            return;
        }
        $this->notifications->sendNow($recipient, $notification, [$next]);
    }

    /**
     * The transport's recipient of a destination.
     *
     * @param  Destination  $destination  Where it goes.
     */
    private static function recipientOf(Destination $destination): MessageRecipient
    {
        return $destination->destination !== null ? MessageRecipient::destination($destination->destination) : MessageRecipient::person((string) $destination->address);
    }
}
