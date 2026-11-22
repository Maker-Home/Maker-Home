<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Blasts\BlastChannel;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Blasts\SendBlastMessage;
use App\Models\Blasts\Blast;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\Announcements\AnnouncementBook;
use App\Services\Notifications\MessageRecords;
use App\Services\Notifications\TextHours;
use App\Support\Blasts\BlastRecipient;
use App\Support\Blasts\BlastSendRun;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\SharedPlace;
use App\Support\PublicId;
use App\Support\SignIn\SinglePurposeLinkSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The pace of the sends of blasts (docs/design.md MSG-4, MSG-8, NTF-7): what the run each minute does, under
 * a lock of its own, so two runs at once are one after the other and the second, finding the lock held,
 * does nothing.
 *
 * A send that is due starts: who it goes to is worked out once, then, and written as its recipients in the
 * transaction that marks it started, under the blast's lock, so a cancel and a start are one after the
 * other and a send started twice writes its recipients once. Then, for the sends under way, the first
 * started first, a fixed number of recipients each run is reached: each one's message is recorded, waiting,
 * and its job queued in the same transaction, so a run that dies leaves either both or neither, and a
 * recipient reached once is never reached again. Of all the sends together a run reaches
 * {@see self::EMAILS_PER_RUN} emails and {@see self::TEXTS_PER_RUN} texts, and texts only in the decent
 * hours; every post to a shared place goes at once. A send reaches no further on a channel while a
 * message of it on that channel still waits to be handed over, so while a transport cannot take messages,
 * or texts wait for the decent hours, no more of them are put in line to run out of tries. The worker hands each message over
 * ({@see BlastHandOver}). A send whose every recipient was reached and none of whose messages still waits
 * is finished.
 *
 * Once a send ended and the links its emails carried have run out, its recipients are purged.
 */
final readonly class BlastSending
{
    /** The lock a run holds. */
    public const string LOCK = 'blasts.send';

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
     * @param  BlastBook  $blasts  The sends due and under way.
     * @param  BlastAudience  $audience  Who a send goes to.
     * @param  BlastRecipients  $recipients  A send's recipients.
     * @param  BlastResults  $results  Whether a send's messages still wait.
     * @param  MessageRecords  $records  Records each message.
     * @param  Dispatcher  $jobs  Queues each message's job, in the transaction that records it.
     * @param  TextHours  $hours  The decent hours.
     * @param  SettingsReader  $settings  How long a link to manage subscriptions works.
     * @param  ConnectionResolverInterface  $connections  The transaction a message and its job are written in. Its default connection is asked at each call.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  AnnouncementBook  $announcements  Stops the send of an announcement that has ended.
     */
    public function __construct(
        private NamedLock $locks,
        private BlastBook $blasts,
        private BlastAudience $audience,
        private BlastRecipients $recipients,
        private BlastResults $results,
        private MessageRecords $records,
        private Dispatcher $jobs,
        private TextHours $hours,
        private SettingsReader $settings,
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private AnnouncementBook $announcements,
    ) {}

    /**
     * Start what is due, reach the next recipients of what is under way and finish what is done.
     *
     * @return ?BlastSendRun What the run did; null where another run holds the lock.
     */
    public function run(): ?BlastSendRun
    {
        if (! $this->locks->takeForSession(self::LOCK, 0)) {
            return null;
        }
        try {
            $started = 0;
            foreach ($this->blasts->due(self::STARTS_PER_RUN) as $blast) {
                if ($this->start($blast)) {
                    $started++;
                }
            }
            $budget = [BlastChannel::Email->value => self::EMAILS_PER_RUN, BlastChannel::Text->value => $this->hours->decentNow() ? self::TEXTS_PER_RUN : 0, BlastChannel::ChatChannel->value => PHP_INT_MAX];
            $reached = 0;
            $finished = 0;
            foreach ($this->blasts->underWay() as $blast) {
                foreach ($blast->channels() as $channel) {
                    $done = $this->reach($blast, $channel, $budget[$channel->value]);
                    $budget[$channel->value] -= $done;
                    $reached += $done;
                }
                if ($this->blasts->finish($blast, fn (Blast $locked): bool => ! $this->recipients->anyWaiting($locked->id) && ! $this->results->anyMessageWaiting($locked))) {
                    $finished++;
                    $this->log->info('A blast\'s send finished', ['blastId' => $blast->public_id]);
                }
            }
            $lifetime = $this->settings->integer(SinglePurposeLinkSettings::lifetime(SinglePurposeLinkType::ManageSubscriptions));
            $this->recipients->purgeEndedBefore(CarbonImmutable::instance($this->clock->now())->subSeconds($lifetime));

            return new BlastSendRun($started, $reached, $finished);
        } finally {
            $this->locks->releaseSession(self::LOCK);
        }
    }

    /**
     * Start one send that is due, writing who it goes to. The send of an announcement that has ended does not
     * start: the announcements set its blast back to a draft.
     *
     * @param  Blast  $blast  The blast.
     * @return bool Whether it was started now.
     */
    private function start(Blast $blast): bool
    {
        if ($this->announcements->stopsSendOfEnded($blast)) {
            $this->log->info('A blast\'s send was not started, its announcement having ended', ['blastId' => $blast->public_id]);

            return false;
        }
        $written = 0;
        $started = $this->blasts->start($blast, function (Blast $locked) use (&$written): void {
            $written = $this->recipients->write($locked->id, $this->audience->recipients($locked));
        });
        if ($started) {
            $this->log->info('A blast\'s send started', ['blastId' => $blast->public_id, 'recipients' => $written]);
        }

        return $started;
    }

    /**
     * Reach the next recipients of one channel of a send, unless a message of it on that channel still
     * waits: record each one's message and queue its job.
     *
     * @param  Blast  $blast  The blast, under way.
     * @param  BlastChannel  $channel  The channel.
     * @param  int  $most  The most to reach.
     * @return int How many were reached.
     */
    private function reach(Blast $blast, BlastChannel $channel, int $most): int
    {
        if ($most <= 0 || $this->results->anyMessageWaitingOn($blast, $channel)) {
            return 0;
        }
        $waiting = $this->recipients->waiting($blast->id, $channel, $most);
        if ($waiting === []) {
            return 0;
        }
        $people = $this->peopleOf($waiting);
        $plugins = $channel === BlastChannel::ChatChannel ? $this->pluginIdsOf($waiting) : [];
        $reached = 0;
        foreach (array_chunk($waiting, self::CHUNK) as $chunk) {
            $reached += $this->connections->connection()->transaction(function () use ($blast, $channel, $chunk, $people, $plugins): int {
                $done = 0;
                foreach ($chunk as $row) {
                    $recipient = $row['recipient'];
                    $person = $recipient->personKey === null ? null : ($people[$recipient->personKey] ?? null);
                    $message = $this->records->record(null, $this->recipientOf($recipient, $person, $plugins), $channel->channel(), self::destinationOf($recipient), [], self::dedupeKey($blast, $recipient), false, $blast->id);
                    if ($this->recipients->recorded($row['id'], $message->id)) {
                        $this->jobs->dispatch(new SendBlastMessage($message->public_id));
                        $done++;
                    }
                }

                return $done;
            });
        }

        return $reached;
    }

    /**
     * The fingerprint of one message of a send: the blast, the channel and where it goes.
     *
     * @param  Blast  $blast  The blast.
     * @param  BlastRecipient  $recipient  The recipient.
     */
    public static function dedupeKey(Blast $blast, BlastRecipient $recipient): string
    {
        return hash('sha256', implode("\n", ['blast', $blast->public_id, $recipient->channel->value, $recipient->destination]));
    }

    /**
     * The recipient as the record of messages takes it.
     *
     * @param  BlastRecipient  $recipient  The recipient.
     * @param  ?Person  $person  The person it is for, where one is.
     * @param  array<int, PublicId>  $plugins  The public ids of the transports a place is at, by row key.
     *
     * @throws \LogicException For a place whose transport is not on record, or a text with no person, which the start never writes.
     */
    private function recipientOf(BlastRecipient $recipient, ?Person $person, array $plugins): Recipient
    {
        return match ($recipient->channel) {
            BlastChannel::Email => $person === null ? Recipient::address($recipient->destination) : Recipient::personAt($person, $recipient->destination),
            BlastChannel::Text => Recipient::personAtNumber($person ?? throw new \LogicException('A text of a blast goes to a person on record.'), $recipient->destination),
            BlastChannel::ChatChannel => Recipient::place(new SharedPlace($plugins[(int) $recipient->pluginRecordId] ?? throw new \LogicException('A shared place names its transport.'), $recipient->where())),
        };
    }

    /**
     * Where a recipient's message goes, as the record of messages keeps it.
     *
     * @param  BlastRecipient  $recipient  The recipient.
     */
    private static function destinationOf(BlastRecipient $recipient): Destination
    {
        return $recipient->channel === BlastChannel::ChatChannel
            ? new Destination(null, $recipient->where(), $recipient->pluginRecordId)
            : new Destination($recipient->destination, null, null);
    }

    /**
     * The people some recipients are for, in one read.
     *
     * @param  list<array{id: int, recipient: BlastRecipient}>  $rows  The recipients.
     * @return array<int, Person> By row key.
     */
    private function peopleOf(array $rows): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (array $row): ?int => $row['recipient']->personKey, $rows))));

        return $keys === [] ? [] : Person::query()->whereIn('id', $keys)->get()->keyBy('id')->all();
    }

    /**
     * The public ids of the transports some places are at, in one read.
     *
     * @param  list<array{id: int, recipient: BlastRecipient}>  $rows  The recipients.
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
