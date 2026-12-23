<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Broadcasts\SendBroadcastMessage;
use App\Models\Broadcasts\Broadcast;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Notifications\MessageRecords;
use App\Services\Notifications\TextHours;
use App\Support\Broadcasts\BroadcastRecipient;
use App\Support\Broadcasts\BroadcastSendRun;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TransportDestination;
use App\Support\PublicId;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The pace of the sends of broadcasts (MSG-4, MSG-8, NTF-7): what the run each minute does, under
 * a lock of its own, so two runs at once are one after the other and the second, finding the lock held,
 * does nothing.
 *
 * A send that is due starts: who it goes to is worked out once, then, and written as its recipients in the
 * transaction that marks it started, under the broadcast's lock, so a cancel and a start are one after the
 * other and a send started twice writes its recipients once. Then, for the sends under way, the first
 * started first, a fixed number of recipients each run is reached: each one's message is recorded, waiting,
 * and its job queued in the same transaction, so a run that dies leaves either both or neither, and a
 * recipient reached once is never reached again. Of all the sends together a run reaches
 * {@see self::EMAILS_PER_RUN} emails and {@see self::TEXTS_PER_RUN} texts, and texts only in the decent
 * hours; every post to a destination goes at once. A send reaches no further on a channel while a
 * message of it on that channel still waits to be handed over, so while a transport cannot take messages,
 * or texts wait for the decent hours, no more of them are put in line to run out of tries. The worker hands
 * each message over ({@see BroadcastHandOver}). A send whose every recipient was reached and none of whose
 * messages still waits is finished. Once a send ended and the links its emails carried have run out, its
 * recipients are purged.
 */
final readonly class BroadcastSending
{
    /** The lock a run holds. */
    public const string LOCK = 'broadcasts.send';

    /** The most emails a run reaches, of every send together. */
    public const int EMAILS_PER_RUN = 300;

    /** The most texts a run reaches, of every send together. */
    public const int TEXTS_PER_RUN = 60;

    /** The most sends a run starts. */
    public const int STARTS_PER_RUN = 20;

    /** The most recipients written in one transaction. */
    private const int CHUNK = 50;

    /**
     * @param  NamedLock  $locks  The run's lock.
     * @param  BroadcastRepository  $broadcasts  The sends due and under way.
     * @param  BroadcastAudience  $audience  Who a send goes to.
     * @param  BroadcastRecipients  $recipients  A send's recipients.
     * @param  BroadcastResults  $results  Whether a send's messages still wait.
     * @param  MessageRecords  $records  Records each message.
     * @param  Dispatcher  $jobs  Queues each message's job, in the transaction that records it.
     * @param  TextHours  $hours  The decent hours.
     * @param  SettingsReader  $settings  How long a link to manage subscriptions works.
     * @param  ConnectionResolverInterface  $connections  The transaction a message and its job are written in.
     *                                                    Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  AnnouncementRepository  $announcements  Stops the send of an announcement that has ended.
     */
    public function __construct(
        private NamedLock $locks,
        private BroadcastRepository $broadcasts,
        private BroadcastAudience $audience,
        private BroadcastRecipients $recipients,
        private BroadcastResults $results,
        private MessageRecords $records,
        private Dispatcher $jobs,
        private TextHours $hours,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private AnnouncementRepository $announcements,
    ) {}

    /**
     * Start what is due, reach the next recipients of what is under way and finish what is done.
     *
     * @return ?BroadcastSendRun What the run did; null where another run holds the lock.
     */
    public function run(): ?BroadcastSendRun
    {
        if (! $this->locks->acquireForSession(self::LOCK, 0)) {
            return null;
        }
        try {
            $started = 0;
            foreach ($this->broadcasts->due(self::STARTS_PER_RUN) as $broadcast) {
                if ($this->start($broadcast)) {
                    $started++;
                }
            }
            $budget = [BroadcastChannel::Email->value => self::EMAILS_PER_RUN, BroadcastChannel::Text->value => $this->hours->decentNow() ? self::TEXTS_PER_RUN : 0, BroadcastChannel::ChatChannel->value => PHP_INT_MAX];
            $reached = 0;
            $finished = 0;
            foreach ($this->broadcasts->underWay() as $broadcast) {
                foreach ($broadcast->channels() as $channel) {
                    $done = $this->reach($broadcast, $channel, $budget[$channel->value]);
                    $budget[$channel->value] -= $done;
                    $reached += $done;
                }
                if ($this->broadcasts->finish($broadcast, fn (Broadcast $locked): bool => ! $this->recipients->anyWaiting($locked->id) && ! $this->results->anyMessageWaiting($locked))) {
                    $finished++;
                    $this->log->info('A broadcast\'s send finished', ['broadcastId' => $broadcast->public_id]);
                }
            }
            $lifetime = $this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::ManageSubscriptions));
            $this->recipients->purgeEndedBefore(CarbonImmutable::instance($this->clock->now())->subSeconds($lifetime));

            return new BroadcastSendRun($started, $reached, $finished);
        } finally {
            $this->locks->releaseForSession(self::LOCK);
        }
    }

    /**
     * Start one send that is due, writing who it goes to. The send of an announcement that has ended does not
     * start: the announcements set its broadcast back to a draft.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return bool Whether it was started now.
     */
    private function start(Broadcast $broadcast): bool
    {
        if ($this->announcements->stopsSendOfEnded($broadcast)) {
            $this->log->info('A broadcast\'s send was not started, its announcement having ended', ['broadcastId' => $broadcast->public_id]);

            return false;
        }
        $written = 0;
        $started = $this->broadcasts->start($broadcast, function (Broadcast $locked) use (&$written): void {
            $written = $this->recipients->write($locked->id, $this->audience->recipients($locked));
        });
        if ($started) {
            $this->log->info('A broadcast\'s send started', ['broadcastId' => $broadcast->public_id, 'recipients' => $written]);
        }

        return $started;
    }

    /**
     * Reach the next recipients of one channel of a send, unless a message of it on that channel still
     * waits: record each one's message and queue its job.
     *
     * @param  Broadcast  $broadcast  The broadcast, under way.
     * @param  BroadcastChannel  $channel  The channel.
     * @param  int  $most  The most to reach.
     * @return int How many were reached.
     */
    private function reach(Broadcast $broadcast, BroadcastChannel $channel, int $most): int
    {
        if ($most <= 0 || $this->results->anyMessageWaitingOn($broadcast, $channel)) {
            return 0;
        }
        $waiting = $this->recipients->waiting($broadcast->id, $channel, $most);
        if ($waiting === []) {
            return 0;
        }
        $people = $this->peopleOf($waiting);
        $plugins = $channel === BroadcastChannel::ChatChannel ? $this->pluginIdsOf($waiting) : [];
        $reached = 0;
        foreach (array_chunk($waiting, self::CHUNK) as $chunk) {
            $reached += $this->connections->connection()->transaction(function () use ($broadcast, $channel, $chunk, $people, $plugins): int {
                $done = 0;
                foreach ($chunk as $row) {
                    $recipient = $row['recipient'];
                    $person = $recipient->personKey === null ? null : ($people[$recipient->personKey] ?? null);
                    $message = $this->records->record(null, $this->recipientOf($recipient, $person, $plugins), $channel->channel(), self::destinationOf($recipient), [], self::dedupeKey($broadcast, $recipient), false, $broadcast->id);
                    if ($this->recipients->recorded($row['id'], $message->id)) {
                        $this->jobs->dispatch(new SendBroadcastMessage($message->public_id));
                        $done++;
                    }
                }

                return $done;
            });
        }

        return $reached;
    }

    /**
     * The fingerprint of one message of a send: the broadcast, the channel and where it goes.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  BroadcastRecipient  $recipient  The recipient.
     */
    public static function dedupeKey(Broadcast $broadcast, BroadcastRecipient $recipient): string
    {
        return hash('sha256', implode("\n", ['broadcast', $broadcast->public_id, $recipient->channel->value, $recipient->destination]));
    }

    /**
     * The recipient as the record of messages takes it.
     *
     * @param  BroadcastRecipient  $recipient  The recipient.
     * @param  ?Person  $person  The person it is for, where one is.
     * @param  array<int, PublicId>  $plugins  The public ids of the transports a destination is at, by row key.
     *
     * @throws \LogicException For a destination whose transport is not on record, or a text with no person,
     *                         which the start never writes.
     */
    private function recipientOf(BroadcastRecipient $recipient, ?Person $person, array $plugins): Recipient
    {
        return match ($recipient->channel) {
            BroadcastChannel::Email => $person === null ? Recipient::address($recipient->destination) : Recipient::personAt($person, $recipient->destination),
            BroadcastChannel::Text => Recipient::personAtNumber($person ?? throw new \LogicException('A text of a broadcast goes to a person on record.'), $recipient->destination),
            BroadcastChannel::ChatChannel => Recipient::destination(new TransportDestination($plugins[(int) $recipient->pluginRecordId] ?? throw new \LogicException('A destination names its transport.'), $recipient->where())),
        };
    }

    /**
     * Where a recipient's message goes, as the record of messages keeps it.
     *
     * @param  BroadcastRecipient  $recipient  The recipient.
     */
    private static function destinationOf(BroadcastRecipient $recipient): Destination
    {
        return $recipient->channel === BroadcastChannel::ChatChannel
            ? new Destination(null, $recipient->where(), $recipient->pluginRecordId)
            : new Destination($recipient->destination, null, null);
    }

    /**
     * The people some recipients are for, in one read.
     *
     * @param  list<array{id: int, recipient: BroadcastRecipient}>  $rows  The recipients.
     * @return array<int, Person> By row key.
     */
    private function peopleOf(array $rows): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (array $row): ?int => $row['recipient']->personKey, $rows))));

        return $keys === [] ? [] : Person::query()->whereIn('id', $keys)->get()->keyBy('id')->all();
    }

    /**
     * The public ids of the transports some destinations are at, in one read.
     *
     * @param  list<array{id: int, recipient: BroadcastRecipient}>  $rows  The recipients.
     * @return array<int, PublicId> By row key.
     */
    private function pluginIdsOf(array $rows): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (array $row): ?int => $row['recipient']->pluginRecordId, $rows))));
        $ids = [];
        foreach ($keys === [] ? [] : PluginRecord::query()->whereIn('id', $keys)->pluck('public_id', 'id')->all() as $key => $publicId) {
            $id = PublicId::fromText((string) $publicId);
            if ($id instanceof PublicId) {
                $ids[(int) $key] = $id;
            }
        }

        return $ids;
    }
}
