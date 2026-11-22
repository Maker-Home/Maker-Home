<?php

declare(strict_types=1);

namespace App\Services\Blasts;

use App\Enums\Blasts\BlastChannel;
use App\Enums\Blasts\BlastStatus;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Notifications\Channel;
use App\Models\Blasts\Blast;
use App\Models\Blasts\BlastList;
use App\Models\Blasts\BlastSharedPlace;
use App\Models\Integrations\PluginRecord;
use App\Models\MailingLists\MailingList;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\MailingLists\MailingListBook;
use App\Services\Notifications\MessageTransports;
use App\Services\Notifications\PostPlaces;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Blasts\BlastChange;
use App\Support\Blasts\BlastWriting;
use App\Support\Notifications\SharedPlace;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The blasts (docs/design.md MSG-4, MSG-7): the one place a blast, its lists and its shared places are
 * made, changed, removed, found and listed, and where its one send is ordered, moved, canceled, started and
 * finished. Each write is audited, in one transaction, with the blast's row locked, so a change, an order,
 * a cancel and the start of a send are one after another.
 *
 * A blast is changed only while it is a draft: once a send is ordered its words and its lists stay as they
 * were sent, and an admin who wants to change a send that has not started cancels it first, which makes the
 * blast a draft again. A send is ordered once and may be moved until it starts; once started it can only be
 * canceled, which stops what was not handed over yet. A blast is removed only while no message of it is on
 * record, a test included, and no send of it started.
 */
final readonly class BlastBook
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each write runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the blasts.
     * @param  ClockInterface  $clock  The time of each moment of a send.
     * @param  MailingListBook  $lists  The lists a blast names.
     * @param  MessageTransports  $transports  The transports a shared place is at.
     * @param  KeyColumns  $keyColumns  Writes who made a blast and who ordered its send, the integration key's columns once they are there.
     * @param  PostPlaces  $postPlaces  The places each transport lists now, whose names a blast's places keep.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private MailingListBook $lists,
        private MessageTransports $transports,
        private KeyColumns $keyColumns,
        private PostPlaces $postPlaces,
    ) {}

    /**
     * Make a blast, a draft.
     *
     * @param  BlastWriting  $writing  The blast.
     * @param  ActedBy  $maker  Who made it: a person, an integration key, or nobody on record.
     * @return Blast|Refusal A refusal with code `unknownReference` naming the field for a list retired or
     *                       not on record, or a shared place at no transport that posts to one.
     */
    public function create(BlastWriting $writing, ActedBy $maker): Blast|Refusal
    {
        $lists = $this->listsNamed($writing->listIds);
        if ($lists instanceof Refusal) {
            return $lists;
        }
        $places = $this->placeRows($writing->places);
        if ($places instanceof Refusal) {
            return $places;
        }

        return $this->connections->connection()->transaction(function () use ($writing, $maker, $lists, $places): Blast {
            $blast = new Blast([
                'name' => $writing->name,
                'subject' => $writing->longVersion?->subject,
                'body' => $writing->longVersion?->body,
                'short_body' => $writing->shortBody,
                'by_email' => in_array(BlastChannel::Email, $writing->channels, true),
                'by_text' => in_array(BlastChannel::Text, $writing->channels, true),
                'by_chat_channel' => in_array(BlastChannel::ChatChannel, $writing->channels, true),
                ...$this->keyColumns->columns($maker, 'blasts', 'made'),
                'send_at' => null,
                ...$this->keyColumns->columns(ActedBy::system(), 'blasts', 'ordered'),
                'started_at' => null,
                'finished_at' => null,
                'canceled_at' => null,
            ]);
            $blast->save();
            $this->replaceLists($blast, $lists);
            $this->replacePlaces($blast, $places);

            return $this->withLists($blast);
        });
    }

    /**
     * Change a draft's fields.
     *
     * @param  Blast  $blast  The blast.
     * @param  BlastChange  $change  What changes.
     * @return Blast|Refusal The blast as it stands after; a refusal with code `alreadySent` once a send of
     *                       it is ordered; `unknownReference` as {@see create()} answers.
     */
    public function change(Blast $blast, BlastChange $change): Blast|Refusal
    {
        $lists = $change->listIds === null ? null : $this->listsNamed($change->listIds);
        if ($lists instanceof Refusal) {
            return $lists;
        }
        $places = $change->places === null ? null : $this->placeRows($change->places);
        if ($places instanceof Refusal) {
            return $places;
        }

        return $this->connections->connection()->transaction(function () use ($blast, $change, $lists, $places): Blast|Refusal {
            $locked = $this->lock($blast);
            if ($locked->status() !== BlastStatus::Draft) {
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
                $locked->by_email = in_array(BlastChannel::Email, $change->channels, true);
                $locked->by_text = in_array(BlastChannel::Text, $change->channels, true);
                $locked->by_chat_channel = in_array(BlastChannel::ChatChannel, $change->channels, true);
            }
            if ($locked->isDirty()) {
                $locked->save();
            }
            if ($lists !== null) {
                $this->replaceLists($locked, $lists);
            }
            if ($places !== null) {
                $this->replacePlaces($locked, $places);
            }

            return $this->withLists($locked);
        });
    }

    /**
     * Remove a blast, its lists and its shared places.
     *
     * @param  Blast  $blast  The blast.
     * @param  bool  $hasMessages  Whether a message of it is on record, a test included, as the record of messages says.
     * @return true|Refusal A refusal with code `alreadySent` once a message of it is on record or a send of it started.
     */
    public function remove(Blast $blast, bool $hasMessages): true|Refusal
    {
        if ($hasMessages) {
            return new Refusal(RefusalCode::AlreadySent, 'A message of this blast was sent, a test among them, so it is kept on record.', 'The blast has a message on record, so it is not removed.');
        }

        return $this->connections->connection()->transaction(function () use ($blast): true|Refusal {
            $locked = $this->lock($blast);
            if ($locked->started_at !== null) {
                return self::alreadySent();
            }
            foreach (BlastList::query()->where('blast_id', $locked->id)->orderBy('id')->lockForUpdate()->get() as $row) {
                $row->delete();
            }
            foreach (BlastSharedPlace::query()->where('blast_id', $locked->id)->orderBy('id')->lockForUpdate()->get() as $row) {
                $row->delete();
            }
            $locked->delete();

            return true;
        });
    }

    /**
     * Order the send of a blast, or move it, for a moment, where the judge finds nothing against it. The
     * judge is asked of the blast's row locked, so what it judges is what is sent: a change made beside it
     * comes wholly before the judgement or waits until the send is set, and is then refused.
     *
     * @param  Blast  $blast  The blast.
     * @param  CarbonImmutable  $sendAt  When it is to start; now for at once.
     * @param  ActedBy  $orderedBy  Who orders it: a person, an integration key, or nobody on record.
     * @param  \Closure(Blast): ?Refusal  $judge  Why the blast, given locked with its lists known, is not to
     *                                            be sent; null where nothing stops it.
     * @return Blast|Refusal The blast; a refusal with code `alreadySent` once its send started; what the
     *                       judge answered.
     */
    public function orderSend(Blast $blast, CarbonImmutable $sendAt, ActedBy $orderedBy, \Closure $judge): Blast|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($blast, $sendAt, $orderedBy, $judge): Blast|Refusal {
            $locked = $this->lock($blast);
            if ($locked->started_at !== null) {
                return self::alreadySent();
            }
            $refused = $judge($locked);
            if ($refused !== null) {
                return $refused;
            }
            $locked->send_at = $sendAt->utc();
            $locked->fill($this->keyColumns->columns($orderedBy, 'blasts', 'ordered'));
            if ($locked->isDirty()) {
                $locked->save();
            }

            return $this->withLists($locked);
        });
    }

    /**
     * Cancel a blast's send: before it starts the blast is a draft again; once started the rest is not sent
     * and it reads canceled. A blast with no send ordered, or canceled already, is answered as it is.
     *
     * @param  Blast  $blast  The blast.
     * @return Blast|Refusal The blast; a refusal with code `alreadySent` once its send finished.
     */
    public function cancelSend(Blast $blast): Blast|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($blast): Blast|Refusal {
            $locked = $this->lock($blast);
            $status = $locked->status();
            if ($status === BlastStatus::Sent) {
                return new Refusal(RefusalCode::AlreadySent, 'This blast was sent already, so there is nothing to cancel.', 'The blast\'s send finished.');
            }
            if ($status === BlastStatus::Scheduled) {
                $locked->send_at = null;
                $locked->fill($this->keyColumns->columns(ActedBy::system(), 'blasts', 'ordered'));
                $locked->save();
            } elseif ($status === BlastStatus::Sending) {
                $locked->canceled_at = $this->now();
                $locked->save();
            }

            return $this->withLists($locked);
        });
    }

    /**
     * Mark a send started, under the blast's lock, and do the work that goes with it in the same
     * transaction: what a send is to go to is written there, so it is written once.
     *
     * @param  Blast  $blast  The blast.
     * @param  \Closure(Blast): void  $work  What is done as it starts, given the blast locked.
     * @return bool Whether it was started now: false where it is not due, or was started, canceled or
     *              set back to a draft by another run first.
     */
    public function start(Blast $blast, \Closure $work): bool
    {
        return $this->connections->connection()->transaction(function () use ($blast, $work): bool {
            $locked = $this->lock($blast);
            if ($locked->status() !== BlastStatus::Scheduled || $locked->send_at === null || $locked->send_at->greaterThan($this->now())) {
                return false;
            }
            $work($locked);
            $locked->started_at = $this->now();
            $locked->save();

            return true;
        });
    }

    /**
     * Mark a send finished, under the blast's lock, where it is still under way and the check, asked under
     * the lock, says nothing of it is left.
     *
     * @param  Blast  $blast  The blast.
     * @param  \Closure(Blast): bool  $done  Whether nothing of the send is left, given the blast locked.
     * @return bool Whether it was finished now.
     */
    public function finish(Blast $blast, \Closure $done): bool
    {
        return $this->connections->connection()->transaction(function () use ($blast, $done): bool {
            $locked = $this->lock($blast);
            if ($locked->status() !== BlastStatus::Sending || ! $done($locked)) {
                return false;
            }
            $locked->finished_at = $this->now();
            $locked->save();

            return true;
        });
    }

    /**
     * A blast by its public id, with its lists known; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Blast
    {
        $blast = Blast::query()->where('public_id', $publicId)->first();

        return $blast === null ? null : $this->withLists($blast);
    }

    /**
     * A blast by its row key, with its lists known; null for none.
     *
     * @param  int  $key  The row key.
     */
    public function findByKey(int $key): ?Blast
    {
        $blast = Blast::query()->whereKey($key)->first();

        return $blast === null ? null : $this->withLists($blast);
    }

    /**
     * The blasts some row keys name, by row key.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Blast>
     */
    public function findManyByKey(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $found = [];
        foreach (Blast::query()->whereIn('id', array_values(array_unique($keys)))->get() as $blast) {
            $found[$blast->id] = $blast;
        }

        return $found;
    }

    /**
     * One page of the blasts, the newest first, of one status where one is asked.
     *
     * @param  PageRequest  $request  The page asked for.
     * @param  ?BlastStatus  $status  Only blasts that stand so; null for all.
     * @return Page<Blast>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $request, ?BlastStatus $status): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Blast::query()->orderByDesc('id');
        match ($status) {
            null => null,
            BlastStatus::Canceled => $query->whereNotNull('canceled_at'),
            BlastStatus::Sent => $query->whereNotNull('finished_at'),
            BlastStatus::Sending => $query->whereNotNull('started_at')->whereNull('finished_at')->whereNull('canceled_at'),
            BlastStatus::Scheduled => $query->whereNotNull('send_at')->whereNull('started_at'),
            BlastStatus::Draft => $query->whereNull('send_at'),
        };

        /** @var Page<Blast>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * The blasts whose send is due now and has not started, the first due first.
     *
     * @param  int  $most  The most to answer.
     * @return list<Blast>
     */
    public function due(int $most): array
    {
        return array_values(Blast::query()->whereNotNull('send_at')->whereNull('started_at')->where('send_at', '<=', $this->now())
            ->orderBy('send_at')->orderBy('id')->limit($most)->get()->all());
    }

    /**
     * The blasts whose send is under way, the first started first.
     *
     * @return list<Blast>
     */
    public function underWay(): array
    {
        return array_values(Blast::query()->whereNotNull('started_at')->whereNull('finished_at')->whereNull('canceled_at')
            ->orderBy('started_at')->orderBy('id')->get()->all());
    }

    /**
     * A blast's mailing lists, in the order they were chosen.
     *
     * @param  Blast  $blast  The blast.
     * @return list<MailingList>
     */
    public function listsOf(Blast $blast): array
    {
        $keys = BlastList::query()->where('blast_id', $blast->id)->orderBy('id')->pluck('mailing_list_id')->all();
        if ($keys === []) {
            return [];
        }
        $byKey = MailingList::query()->whereIn('id', $keys)->get()->keyBy('id')->all();

        return array_values(array_filter(array_map(static fn (int $key): ?MailingList => $byKey[$key] ?? null, $keys)));
    }

    /**
     * The shared places a blast is posted to, in the order they were chosen, each with its transport's
     * row key and the name its transport listed for it when it was written, null where it did not.
     *
     * @param  Blast  $blast  The blast.
     * @return list<array{place: SharedPlace, pluginRecordId: int, name: ?string}>
     *
     * @throws \LogicException When a place's transport has no public id, which only a broken row can be.
     */
    public function placesOf(Blast $blast): array
    {
        $rows = BlastSharedPlace::query()->where('blast_id', $blast->id)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $pluginIds = PluginRecord::query()->whereKey($rows->pluck('plugin_id')->all())->pluck('public_id', 'id')->all();
        $places = [];
        foreach ($rows as $row) {
            $id = PublicId::fromText((string) ($pluginIds[$row->plugin_id] ?? ''));
            if (! $id instanceof PublicId) {
                throw new \LogicException('A shared place names its transport.');
            }
            $places[] = ['place' => new SharedPlace($id, $row->place), 'pluginRecordId' => $row->plugin_id, 'name' => $row->name];
        }

        return $places;
    }

    /**
     * The refusal of a change of a blast whose send was ordered.
     */
    public static function alreadySent(): Refusal
    {
        return new Refusal(RefusalCode::AlreadySent, 'A send of this blast is set or done, so it is not changed. Cancel a send that has not started to change the blast.', 'The blast\'s send was ordered, started or finished.');
    }

    /**
     * The blast's row, locked until the caller's transaction ends, with its lists known.
     *
     * @param  Blast  $blast  The blast.
     */
    private function lock(Blast $blast): Blast
    {
        $locked = Blast::query()->whereKey($blast->id)->lockForUpdate()->firstOrFail();

        return $this->withLists($locked);
    }

    /**
     * The blast, told the public ids of its lists.
     *
     * @param  Blast  $blast  The blast.
     */
    private function withLists(Blast $blast): Blast
    {
        $ids = MailingList::query()->whereIn('id', BlastList::query()->select('mailing_list_id')->where('blast_id', $blast->id))->orderBy('id')->pluck('public_id')->all();
        $blast->knowLists(array_values(array_map(static fn (mixed $id): string => (string) $id, $ids)));

        return $blast;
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
     * The rows of some shared places, each at a transport that can post to one, each with the name its
     * transport lists for it now, null where it does not list the place now or cannot tell. Each transport
     * is asked its places once.
     *
     * @param  list<SharedPlace>  $places  The places.
     * @return list<array{plugin_id: int, place: string, name: ?string}>|Refusal A refusal with code `unknownReference` naming the first that is not.
     */
    private function placeRows(array $places): array|Refusal
    {
        $rows = [];
        $names = [];
        foreach ($places as $index => $place) {
            $plugin = $this->transports->installed($place->pluginId);
            if ($plugin?->recordId === null || ! MessageTransports::carries($plugin, Channel::ChatChannel)) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the shared places is at no transport that can post to it.', 'Each shared place names an installed message transport that declares it carries chat to a shared place.', ["sharedPlaces.{$index}.pluginId" => 'No such transport posts to a shared place.']);
            }
            $key = $place->pluginId->value;
            if (! array_key_exists($key, $names)) {
                $listed = $this->postPlaces->of($place->pluginId);
                $names[$key] = [];
                foreach ($listed instanceof Refusal ? [] : $listed as $one) {
                    $names[$key][$one->place] = $one->name;
                }
            }
            $rows[(int) $plugin->recordId.':'.$place->place] = ['plugin_id' => (int) $plugin->recordId, 'place' => $place->place, 'name' => $names[$key][$place->place] ?? null];
        }

        return array_values($rows);
    }

    /**
     * Replace a blast's lists with the ones given, keeping those that stay.
     *
     * @param  Blast  $blast  The blast.
     * @param  list<MailingList>  $lists  The lists.
     */
    private function replaceLists(Blast $blast, array $lists): void
    {
        $wanted = [];
        foreach ($lists as $list) {
            $wanted[$list->id] = $list;
        }
        foreach (BlastList::query()->where('blast_id', $blast->id)->orderBy('id')->lockForUpdate()->get() as $existing) {
            if (isset($wanted[$existing->mailing_list_id])) {
                unset($wanted[$existing->mailing_list_id]);

                continue;
            }
            $existing->delete();
        }
        foreach ($wanted as $list) {
            (new BlastList(['blast_id' => $blast->id, 'mailing_list_id' => $list->id]))->save();
        }
    }

    /**
     * Replace a blast's shared places with the ones given, keeping those that stay.
     *
     * @param  Blast  $blast  The blast.
     * @param  list<array{plugin_id: int, place: string, name: ?string}>  $rows  The places, by transport row key, each with its name now.
     */
    private function replacePlaces(Blast $blast, array $rows): void
    {
        $wanted = [];
        foreach ($rows as $row) {
            $wanted[$row['plugin_id'].':'.$row['place']] = $row;
        }
        foreach (BlastSharedPlace::query()->where('blast_id', $blast->id)->orderBy('id')->lockForUpdate()->get() as $existing) {
            $key = $existing->plugin_id.':'.$existing->place;
            if (isset($wanted[$key])) {
                unset($wanted[$key]);

                continue;
            }
            $existing->delete();
        }
        foreach ($wanted as $row) {
            (new BlastSharedPlace(['blast_id' => $blast->id, ...$row]))->save();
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
