<?php

declare(strict_types=1);

namespace App\Services\Broadcasts;

use App\Contracts\Notifications\MessageOriginReader;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Models\Broadcasts\Broadcast;
use App\Models\Broadcasts\BroadcastDestination;
use App\Models\Broadcasts\BroadcastList;
use App\Models\Integrations\PluginRecord;
use App\Models\MailingLists\MailingList;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\MailingLists\MailingListRepository;
use App\Services\Notifications\MessageTransports;
use App\Services\Notifications\PostDestinations;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Broadcasts\BroadcastChange;
use App\Support\Broadcasts\BroadcastWriting;
use App\Support\Notifications\MessageWriter;
use App\Support\Notifications\TransportDestination;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The broadcasts (MSG-4, MSG-7): the one place a broadcast, its lists and its destinations are
 * made, changed, removed, found and listed, and where its one send is ordered, moved, canceled, started and
 * finished. Each write is audited, in one transaction, with the broadcast's row locked, so a change, an order,
 * a cancel and the start of a send are one after another.
 *
 * A broadcast is changed only while it is a draft: once a send is ordered its words and its lists stay as they
 * were sent, and an admin who wants to change a send that has not started cancels it first, which makes the
 * broadcast a draft again. A send is ordered once and may be moved until it starts; once started it can only be
 * canceled, which stops what was not handed over yet. A broadcast is removed only while no message of it is on
 * record, a test included, and no send of it started.
 */
final readonly class BroadcastRepository implements MessageOriginReader
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each write runs in. Its default
     *                                                    connection is asked at each call.
     * @param  CursorPager  $pager  Pages the broadcasts.
     * @param  ClockInterface  $clock  The time of each moment of a send.
     * @param  MailingListRepository  $lists  The lists a broadcast names.
     * @param  MessageTransports  $transports  The transports a destination is at.
     * @param  KeyColumns  $keyColumns  Writes who made a broadcast and who ordered its send, the integration
     *                                  key's columns where the database has them.
     * @param  PostDestinations  $destinations  The destinations each transport lists now, whose names a
     *                                          broadcast's destinations keep.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private MailingListRepository $lists,
        private MessageTransports $transports,
        private KeyColumns $keyColumns,
        private PostDestinations $destinations,
    ) {}

    /**
     * Make a broadcast, a draft.
     *
     * @param  BroadcastWriting  $writing  The broadcast.
     * @param  ActedBy  $maker  Who made it: a person, an integration key, or nobody on record.
     * @return Broadcast|Refusal A refusal with code `unknownReference` naming the field for a list retired or
     *                           not on record, or a destination at no transport that posts to one.
     */
    public function create(BroadcastWriting $writing, ActedBy $maker): Broadcast|Refusal
    {
        $lists = $this->listsNamed($writing->listIds);
        if ($lists instanceof Refusal) {
            return $lists;
        }
        $destinations = $this->destinationRows($writing->destinations);
        if ($destinations instanceof Refusal) {
            return $destinations;
        }

        return $this->connections->connection()->transaction(function () use ($writing, $maker, $lists, $destinations): Broadcast {
            $broadcast = new Broadcast([
                'name' => $writing->name,
                'subject' => $writing->longVersion?->subject,
                'body' => $writing->longVersion?->body,
                'short_body' => $writing->shortBody,
                'by_email' => in_array(BroadcastChannel::Email, $writing->channels, true),
                'by_text' => in_array(BroadcastChannel::Text, $writing->channels, true),
                'by_chat_channel' => in_array(BroadcastChannel::ChatChannel, $writing->channels, true),
                ...$this->keyColumns->columns($maker, 'broadcasts', 'made'),
                'send_at' => null,
                ...$this->keyColumns->columns(ActedBy::system(), 'broadcasts', 'ordered'),
                'started_at' => null,
                'finished_at' => null,
                'canceled_at' => null,
            ]);
            $broadcast->save();
            $this->replaceLists($broadcast, $lists);
            $this->replaceDestinations($broadcast, $destinations);

            return $this->withLists($broadcast);
        });
    }

    /**
     * Change a draft's fields.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  BroadcastChange  $change  What changes.
     * @return Broadcast|Refusal The broadcast as it stands after; a refusal with code `alreadySent` once a send of
     *                           it is ordered; `unknownReference` as {@see create()} answers.
     */
    public function change(Broadcast $broadcast, BroadcastChange $change): Broadcast|Refusal
    {
        $lists = $change->listIds === null ? null : $this->listsNamed($change->listIds);
        if ($lists instanceof Refusal) {
            return $lists;
        }
        $destinations = $change->destinations === null ? null : $this->destinationRows($change->destinations);
        if ($destinations instanceof Refusal) {
            return $destinations;
        }

        return $this->connections->connection()->transaction(function () use ($broadcast, $change, $lists, $destinations): Broadcast|Refusal {
            $locked = $this->lock($broadcast);
            if ($locked->status() !== BroadcastStatus::Draft) {
                return self::alreadySent();
            }
            if ($change->name !== null) {
                $locked->name = $change->name;
            }
            if ($change->changesLongVersion) {
                $locked->subject = $change->longVersion?->subject;
                $locked->body = $change->longVersion?->body;
            }
            if ($change->changesShortVersion) {
                $locked->short_body = $change->shortBody;
            }
            if ($change->channels !== null) {
                $locked->by_email = in_array(BroadcastChannel::Email, $change->channels, true);
                $locked->by_text = in_array(BroadcastChannel::Text, $change->channels, true);
                $locked->by_chat_channel = in_array(BroadcastChannel::ChatChannel, $change->channels, true);
            }
            if ($locked->isDirty()) {
                $locked->save();
            }
            if ($lists !== null) {
                $this->replaceLists($locked, $lists);
            }
            if ($destinations !== null) {
                $this->replaceDestinations($locked, $destinations);
            }

            return $this->withLists($locked);
        });
    }

    /**
     * Remove a broadcast, its lists and its destinations.
     *
     * @param  bool  $hasMessages  Whether a message of it is on record, a test included, as the record of
     *                             messages says.
     * @return true|Refusal A refusal with code `alreadySent` once a message of it is on record or a send of it
     *                      started.
     */
    public function remove(Broadcast $broadcast, bool $hasMessages): true|Refusal
    {
        if ($hasMessages) {
            return new Refusal(RefusalCode::AlreadySent, 'A message of this broadcast was sent, a test among them, so it is kept on record.', 'The broadcast has a message on record, so it is not removed.');
        }

        return $this->connections->connection()->transaction(function () use ($broadcast): true|Refusal {
            $locked = $this->lock($broadcast);
            if ($locked->started_at !== null) {
                return self::alreadySent();
            }
            foreach (BroadcastList::query()->where('broadcast_id', $locked->id)->orderBy('id')->lockForUpdate()->get() as $row) {
                $row->delete();
            }
            foreach (BroadcastDestination::query()->where('broadcast_id', $locked->id)->orderBy('id')->lockForUpdate()->get() as $row) {
                $row->delete();
            }
            $locked->delete();

            return true;
        });
    }

    /**
     * Order the send of a broadcast, or move it, for a moment, where the judge finds nothing against it. The
     * judge is asked of the broadcast's row locked, so what it judges is what is sent: a change made beside it
     * comes wholly before the judgement or waits until the send is set, and is then refused.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  CarbonImmutable  $sendAt  When it is to start; now for at once.
     * @param  ActedBy  $orderedBy  Who orders it: a person, an integration key, or nobody on record.
     * @param  \Closure(Broadcast): ?Refusal  $judge  Why the broadcast, given locked with its lists known, is not to
     *                                                be sent; null where nothing stops it.
     * @return Broadcast|Refusal The broadcast; a refusal with code `alreadySent` once its send started; what the
     *                           judge answered.
     */
    public function orderSend(Broadcast $broadcast, CarbonImmutable $sendAt, ActedBy $orderedBy, \Closure $judge): Broadcast|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($broadcast, $sendAt, $orderedBy, $judge): Broadcast|Refusal {
            $locked = $this->lock($broadcast);
            if ($locked->started_at !== null) {
                return self::alreadySent();
            }
            $refused = $judge($locked);
            if ($refused !== null) {
                return $refused;
            }
            $locked->send_at = $sendAt->utc();
            $locked->fill($this->keyColumns->columns($orderedBy, 'broadcasts', 'ordered'));
            if ($locked->isDirty()) {
                $locked->save();
            }

            return $this->withLists($locked);
        });
    }

    /**
     * Cancel a broadcast's send: before it starts the broadcast is a draft again; once started the rest is not sent
     * and it reads canceled. A broadcast with no send ordered, or canceled already, is answered as it is.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return Broadcast|Refusal The broadcast; a refusal with code `alreadySent` once its send finished.
     */
    public function cancelSend(Broadcast $broadcast): Broadcast|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($broadcast): Broadcast|Refusal {
            $locked = $this->lock($broadcast);
            $status = $locked->status();
            if ($status === BroadcastStatus::Sent) {
                return new Refusal(RefusalCode::AlreadySent, 'This broadcast was sent already, so there is nothing to cancel.', 'The broadcast\'s send finished.');
            }
            if ($status === BroadcastStatus::Scheduled) {
                $locked->send_at = null;
                $locked->fill($this->keyColumns->columns(ActedBy::system(), 'broadcasts', 'ordered'));
                $locked->save();
            } elseif ($status === BroadcastStatus::Sending) {
                $locked->canceled_at = $this->now();
                $locked->save();
            }

            return $this->withLists($locked);
        });
    }

    /**
     * Mark a send started, under the broadcast's lock, and do the work that goes with it in the same
     * transaction: what a send is to go to is written there, so it is written once.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  \Closure(Broadcast): void  $work  What is done as it starts, given the broadcast locked.
     * @return bool Whether it was started now: false where it is not due, or was started, canceled or
     *              set back to a draft by another run first.
     */
    public function start(Broadcast $broadcast, \Closure $work): bool
    {
        return $this->connections->connection()->transaction(function () use ($broadcast, $work): bool {
            $locked = $this->lock($broadcast);
            if ($locked->status() !== BroadcastStatus::Scheduled || $locked->send_at === null || $locked->send_at->greaterThan($this->now())) {
                return false;
            }
            $work($locked);
            $locked->started_at = $this->now();
            $locked->save();

            return true;
        });
    }

    /**
     * Mark a send finished, under the broadcast's lock, where it is still under way and the check, asked under
     * the lock, says nothing of it is left.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  \Closure(Broadcast): bool  $done  Whether nothing of the send is left, given the broadcast locked.
     * @return bool Whether it was finished now.
     */
    public function finish(Broadcast $broadcast, \Closure $done): bool
    {
        return $this->connections->connection()->transaction(function () use ($broadcast, $done): bool {
            $locked = $this->lock($broadcast);
            if ($locked->status() !== BroadcastStatus::Sending || ! $done($locked)) {
                return false;
            }
            $locked->finished_at = $this->now();
            $locked->save();

            return true;
        });
    }

    /**
     * A broadcast by its public id, with its lists known; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Broadcast
    {
        $broadcast = Broadcast::query()->where('public_id', $publicId)->first();

        return $broadcast === null ? null : $this->withLists($broadcast);
    }

    /**
     * A broadcast by its row key, with its lists known; null for none.
     *
     * @param  int  $key  The row key.
     */
    public function findByKey(int $key): ?Broadcast
    {
        $broadcast = Broadcast::query()->whereKey($key)->first();

        return $broadcast === null ? null : $this->withLists($broadcast);
    }

    /**
     * The broadcasts some row keys name, by row key.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Broadcast>
     */
    public function findManyByKey(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $found = [];
        foreach (Broadcast::query()->whereIn('id', array_values(array_unique($keys)))->get() as $broadcast) {
            $found[$broadcast->id] = $broadcast;
        }

        return $found;
    }

    /**
     * Who the messages of some broadcasts are from, read in one statement: the person or the key that ordered
     * each one's send, or, for a broadcast only tested so far, the one that made it, so an instructor's message
     * to everyone registered for their class reads as from the instructor (MSG-8, EVT-11).
     *
     * @param  list<string>  $origins  The broadcasts' row keys, as text.
     * @return array<int, MessageWriter> By the broadcast's row key.
     */
    #[\Override]
    public function getWriters(array $origins): array
    {
        $keys = array_values(array_unique(array_map(intval(...), $origins)));
        if ($keys === []) {
            return [];
        }
        $writers = [];
        foreach (Broadcast::query()->whereIn('id', $keys)->get(['id', 'made_by_person_id', 'made_by_integration_key_id', 'ordered_by_person_id', 'ordered_by_integration_key_id', 'send_at']) as $broadcast) {
            $ordered = $broadcast->ordered_by_person_id !== null || $broadcast->ordered_by_integration_key_id !== null;
            $writers[$broadcast->id] = $ordered
                ? new MessageWriter($broadcast->ordered_by_person_id, $broadcast->ordered_by_integration_key_id, null, null)
                : new MessageWriter($broadcast->made_by_person_id, $broadcast->made_by_integration_key_id, null, null);
        }

        return $writers;
    }

    /**
     * One page of the broadcasts, the newest first, of one status where one is asked.
     *
     * @param  PageRequest  $request  The page asked for.
     * @param  ?BroadcastStatus  $status  Only broadcasts that stand so; null for all.
     * @return Page<Broadcast>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $request, ?BroadcastStatus $status): Page|Refusal
    {
        /** @var Page<Broadcast>|Refusal */
        return $this->pager->page($this->listQuery($status), $request);
    }

    /**
     * A broadcast's place in the list as {@see self::page()} gives it, from the same query: the broadcasts on
     * either side, its place and the total. One the filter does not keep holds its place by its row key and is
     * not in the list.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  ?BroadcastStatus  $status  Only broadcasts that stand so; null for all.
     * @return Neighbors<Broadcast>
     */
    public function neighbors(Broadcast $broadcast, ?BroadcastStatus $status): Neighbors
    {
        /** @var Neighbors<Broadcast> */
        return $this->pager->neighbors($this->listQuery($status), $broadcast);
    }

    /**
     * The list of broadcasts, as a page of it and a broadcast's neighbors both read it: the newest first, by
     * row key, which is total and holds no null. Where each stands is {@see Broadcast::status()}'s rule, kept
     * here as query conditions.
     *
     * @param  ?BroadcastStatus  $status  Only broadcasts that stand so; null for all.
     * @return Builder<Model> The pager takes any model's query.
     */
    private function listQuery(?BroadcastStatus $status): Builder
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Broadcast::query()->orderByDesc('id');
        match ($status) {
            null => null,
            BroadcastStatus::Canceled => $query->whereNotNull('canceled_at'),
            BroadcastStatus::Sent => $query->whereNotNull('finished_at'),
            BroadcastStatus::Sending => $query->whereNotNull('started_at')->whereNull('finished_at')->whereNull('canceled_at'),
            BroadcastStatus::Scheduled => $query->whereNotNull('send_at')->whereNull('started_at'),
            BroadcastStatus::Draft => $query->whereNull('send_at'),
        };

        return $query;
    }

    /**
     * The broadcasts whose send is due now and has not started, the first due first.
     *
     * @param  int  $most  The most to answer.
     * @return list<Broadcast>
     */
    public function due(int $most): array
    {
        return array_values(Broadcast::query()->whereNotNull('send_at')->whereNull('started_at')->where('send_at', '<=', $this->now())
            ->orderBy('send_at')->orderBy('id')->limit($most)->get()->all());
    }

    /**
     * The broadcasts whose send is under way, the first started first.
     *
     * @return list<Broadcast>
     */
    public function underWay(): array
    {
        return array_values(Broadcast::query()->whereNotNull('started_at')->whereNull('finished_at')->whereNull('canceled_at')
            ->orderBy('started_at')->orderBy('id')->get()->all());
    }

    /**
     * A broadcast's mailing lists, in the order they were chosen.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return list<MailingList>
     */
    public function listsOf(Broadcast $broadcast): array
    {
        $keys = BroadcastList::query()->where('broadcast_id', $broadcast->id)->orderBy('id')->pluck('mailing_list_id')->all();
        if ($keys === []) {
            return [];
        }
        $byKey = MailingList::query()->whereIn('id', $keys)->get()->keyBy('id')->all();

        return array_values(array_filter(array_map(static fn (int $key): ?MailingList => $byKey[$key] ?? null, $keys)));
    }

    /**
     * The destinations a broadcast is posted to, in the order they were chosen, each with its transport's
     * row key and the name its transport listed for it when it was written, null where it did not.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @return list<array{destination: TransportDestination, pluginRecordId: int, name: ?string}>
     *
     * @throws \LogicException When a destination's transport has no public id, which only a broken row can be.
     */
    public function placesOf(Broadcast $broadcast): array
    {
        $rows = BroadcastDestination::query()->where('broadcast_id', $broadcast->id)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $pluginIds = PluginRecord::query()->whereKey($rows->pluck('plugin_id')->all())->pluck('public_id', 'id')->all();
        $destinations = [];
        foreach ($rows as $row) {
            $id = PublicId::fromText((string) ($pluginIds[$row->plugin_id] ?? ''));
            if (! $id instanceof PublicId) {
                throw new \LogicException('A destination names its transport.');
            }
            $destinations[] = ['destination' => new TransportDestination($id, $row->destination), 'pluginRecordId' => $row->plugin_id, 'name' => $row->name];
        }

        return $destinations;
    }

    /**
     * The refusal of a change of a broadcast whose send was ordered.
     */
    public static function alreadySent(): Refusal
    {
        return new Refusal(RefusalCode::AlreadySent, 'A send of this broadcast is set or done, so it is not changed. Cancel a send that has not started to change the broadcast.', 'The broadcast\'s send was ordered, started or finished.');
    }

    /**
     * The broadcast's row, locked until the caller's transaction ends, with its lists known.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    private function lock(Broadcast $broadcast): Broadcast
    {
        $locked = Broadcast::query()->whereKey($broadcast->id)->lockForUpdate()->firstOrFail();

        return $this->withLists($locked);
    }

    /**
     * The broadcast, told the public ids of its lists.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    private function withLists(Broadcast $broadcast): Broadcast
    {
        $ids = MailingList::query()->whereIn('id', BroadcastList::query()->select('mailing_list_id')->where('broadcast_id', $broadcast->id))->orderBy('id')->pluck('public_id')->all();
        $broadcast->knowLists(array_values(array_map(static fn (mixed $id): string => (string) $id, $ids)));

        return $broadcast;
    }

    /**
     * The lists some public ids name, each in use and on record.
     *
     * @param  list<string>  $listIds  The ids.
     * @return list<MailingList>|Refusal A refusal with code `unknownReference` naming the first that is not.
     */
    private function listsNamed(array $listIds): array|Refusal
    {
        $lists = [];
        foreach ($listIds as $index => $listId) {
            $list = $this->lists->find($listId);
            if ($list === null || $list->retired_at !== null) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the mailing lists is not on record, or was deleted.', 'Each list names a mailing list in use.', ["lists.{$index}" => 'No mailing list in use has this id.']);
            }
            $lists[] = $list;
        }

        return $lists;
    }

    /**
     * The rows of some destinations, each at a transport that can post to one, each with the name its
     * transport lists for it now, null where it does not list the destination now or cannot tell. Each transport
     * is asked its destinations once.
     *
     * @param  list<TransportDestination>  $destinations  The destinations.
     * @return list<array{plugin_id: int, destination: string, name: ?string}>|Refusal A refusal with code
     *                                                                                 `unknownReference` naming
     *                                                                                 the first that is not.
     */
    private function destinationRows(array $destinations): array|Refusal
    {
        $rows = [];
        $names = [];
        foreach ($destinations as $index => $destination) {
            $plugin = $this->transports->installed($destination->pluginId);
            if ($plugin?->recordId === null || ! MessageTransports::carries($plugin, Channel::ChatChannel)) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the destinations is at no transport that can post to it.', 'Each destination names an installed message transport that declares it carries chat to a destination.', ["destinations.{$index}.pluginId" => 'No such transport posts to a destination.']);
            }
            $key = $destination->pluginId->value;
            if (! array_key_exists($key, $names)) {
                $listed = $this->destinations->list($destination->pluginId);
                $names[$key] = [];
                foreach ($listed instanceof Refusal ? [] : $listed as $one) {
                    $names[$key][$one->id] = $one->name;
                }
            }
            $rows[(int) $plugin->recordId.':'.$destination->destination] = ['plugin_id' => (int) $plugin->recordId, 'destination' => $destination->destination, 'name' => $names[$key][$destination->destination] ?? null];
        }

        return array_values($rows);
    }

    /**
     * Replace a broadcast's lists with the ones given, keeping those that stay.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  list<MailingList>  $lists  The lists.
     */
    private function replaceLists(Broadcast $broadcast, array $lists): void
    {
        $wanted = [];
        foreach ($lists as $list) {
            $wanted[$list->id] = $list;
        }
        foreach (BroadcastList::query()->where('broadcast_id', $broadcast->id)->orderBy('id')->lockForUpdate()->get() as $existing) {
            if (isset($wanted[$existing->mailing_list_id])) {
                unset($wanted[$existing->mailing_list_id]);

                continue;
            }
            $existing->delete();
        }
        foreach ($wanted as $list) {
            (new BroadcastList(['broadcast_id' => $broadcast->id, 'mailing_list_id' => $list->id]))->save();
        }
    }

    /**
     * Replace a broadcast's destinations with the ones given, keeping those that stay.
     *
     * @param  list<array{plugin_id: int, destination: string, name: ?string}>  $rows  The destinations, each
     *                                                                                 with its name now.
     */
    private function replaceDestinations(Broadcast $broadcast, array $rows): void
    {
        $wanted = [];
        foreach ($rows as $row) {
            $wanted[$row['plugin_id'].':'.$row['destination']] = $row;
        }
        foreach (BroadcastDestination::query()->where('broadcast_id', $broadcast->id)->orderBy('id')->lockForUpdate()->get() as $existing) {
            $key = $existing->plugin_id.':'.$existing->destination;
            if (isset($wanted[$key])) {
                unset($wanted[$key]);

                continue;
            }
            $existing->delete();
        }
        foreach ($wanted as $row) {
            (new BroadcastDestination(['broadcast_id' => $broadcast->id, ...$row]))->save();
        }
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
