<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\NamedLock;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Announcements\Announcement;
use App\Models\Announcements\AnnouncementPin;
use App\Models\Broadcasts\Broadcast;
use App\Models\Integrations\PluginRecord;
use App\Models\MailingLists\MailingList;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastSendOrders;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\MailingLists\MailingListRepository;
use App\Services\Notifications\PostDestinations;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementChange;
use App\Support\Announcements\AnnouncementRefused;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Announcements\CheckedAnnouncement;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Broadcasts\BroadcastChange;
use App\Support\Broadcasts\BroadcastLongVersion;
use App\Support\Broadcasts\BroadcastWriting;
use App\Support\MailingLists\MailingListWriting;
use App\Support\Notifications\TransportDestination;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The announcements (MSG-12): the one place an announcement is posted, changed, retired, found
 * and listed. Each write is audited, in one transaction, with the announcement's row locked for a change or
 * a retire.
 *
 * Posting sends it once, at its start. Where email, text or a destination is ticked, one broadcast carries
 * it, made and ordered for the start (now, where the start is not to come) by the broadcasts part's own
 * code in the same transaction as the announcement: its title as the broadcast's name and subject, its body
 * as the long version, and the title and body as the short version, to the computed list of the members in
 * good standing, by the channels ticked and to the destinations ticked. Who it reaches, the unsubscribes,
 * the do-not-send list, consent to texts and the pace are the broadcast's; nothing here holds a recipient,
 * sends or calls a transport. A step the broadcasts part refuses rolls the announcement back with the
 * broadcast, so a refusal leaves nothing. A repeat of the call is the idempotency key's, which answers the
 * first result. Each pinned destination it is kept in is ticked in the same transaction, with the name its
 * transport listed for it; the ticks are fixed once posted, and the job that keeps the destinations
 * ({@see PinSync}) puts it up there at its start and takes it down at its end, so a change and a retire
 * only change what that job works out. Changing it changes its title, body, website choice and end on the
 * homes; what was sent stays sent. While it is scheduled and its broadcast's send has not started, its start
 * may change too. While its broadcast's send has not started, whatever the announcement's status, a new
 * title, body or start is carried into the broadcast, which is ordered again for the start, all under the
 * announcement's lock and then the broadcast's, so a send that starts beside it either starts first, and is
 * left whole, or waits and finds the broadcast moved. Retiring it ends it at once, and cancels a send of its
 * broadcast that has not started; it stays on record with its broadcast. An ended announcement is changed no
 * more, and a send of its broadcast that comes due after it ended does not start: the broadcast is set back
 * to a draft.
 */
final readonly class AnnouncementRepository
{
    /** The lock under which the list of the members in good standing is found or made once. */
    private const string LIST_LOCK = 'announcements.membersList';

    /** How long a post waits for another to find or make the list, in seconds. */
    private const float LIST_LOCK_WAIT_SECONDS = 10.0;

    /** What a person is told of an end that does not come after the start. */
    private const string END_BEFORE_START = 'The end must come after the start.';

    /** The name the list of the members in good standing is made with. */
    private const string LIST_NAME = 'Members in good standing';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each write runs in. Its default
     *                                                    connection is asked at each call.
     * @param  CursorPager  $pager  Pages the announcements.
     * @param  ClockInterface  $clock  The time now: a post's start where none is given, where each stands, and
     *                                 when one is retired.
     * @param  KeyColumns  $keyColumns  Writes who posted it.
     * @param  NamedLock  $locks  Holds the list of the members in good standing to one.
     * @param  MailingListRepository  $lists  Makes that list.
     * @param  BroadcastRepository  $broadcasts  Makes the broadcast.
     * @param  BroadcastSendOrders  $orders  Judges and orders its send.
     * @param  PostDestinations  $destinations  The destinations each transport ticked lists now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private KeyColumns $keyColumns,
        private NamedLock $locks,
        private MailingListRepository $lists,
        private BroadcastRepository $broadcasts,
        private BroadcastSendOrders $orders,
        private PostDestinations $destinations,
    ) {}

    /**
     * Post an announcement, and send it where it is ticked.
     *
     * @param  AnnouncementWriting  $writing  The announcement and its ticks.
     * @param  ActedBy  $poster  Who posts it: a person, or an integration key.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the poster may not send the broadcast, given
     *                                                  locked; null where they may.
     * @return Announcement|Refusal A refusal with code `unknownReference` naming the field for a destination
     *                              its transport does not list, or at no transport on that posts to one,
     *                              and for a pinned destination not listed now with the most it holds;
     *                              `unavailable` when a transport cannot list its destinations now; and those the
     *                              broadcasts part gives for a send it does not order: `settingsNeeded`,
     *                              `channelUnsupported`, `invalidArgument` and `permissionMissing`. A start is taken
     *                              as given, one passed among them: the request refuses a start passed.
     *                              `invalidArgument` naming `endsAt` for an end not after the start it writes,
     *                              asked before any transport is.
     */
    public function post(AnnouncementWriting $writing, ActedBy $poster, \Closure $allowed): Announcement|Refusal
    {
        $checked = $this->check($writing);

        return $checked instanceof Refusal ? $checked : $this->write($checked, $poster, $allowed);
    }

    /**
     * Check an announcement before it is written: its start fixed, the moment now where none is given, its
     * end after that start, and each destination and pinned destination listed by its transport now. It asks
     * the transports over the network, so it opens no transaction and locks nothing itself, and a caller asks
     * it before locking any session or announcement. Through the API the layer's own transaction is open when
     * it is asked.
     *
     * @param  AnnouncementWriting  $writing  The announcement and its ticks.
     * @return CheckedAnnouncement|Refusal A refusal with code `invalidArgument` naming `endsAt` for an end not
     *                                     after the start, asked before any transport is;
     *                                     `unknownReference` naming the field for a destination its
     *                                     transport does not list, or at no transport on that posts to one,
     *                                     and for a pinned destination not listed now with the most it holds;
     *                                     `unavailable` when a transport cannot list its destinations now.
     */
    public function check(AnnouncementWriting $writing): CheckedAnnouncement|Refusal
    {
        $startsAt = ($writing->startsAt ?? $this->now())->utc();
        if ($writing->endsAt->lessThanOrEqualTo($startsAt)) {
            return StandardRefusals::invalidArgument(['endsAt' => self::END_BEFORE_START], 'The end comes after the start.');
        }
        $listings = [];
        $listed = $this->findUnlistedDestination($writing, $listings);
        if ($listed !== null) {
            return $listed;
        }
        $kept = $this->pinRows($writing, $listings);

        return $kept instanceof Refusal ? $kept : new CheckedAnnouncement($writing, $startsAt, $kept);
    }

    /**
     * Write an announcement checked, with its broadcast ordered for its start where it is sent anywhere, and the
     * ticks of its pinned destinations, in one transaction. Called inside a caller's transaction, it runs as a
     * savepoint of it, so a refusal undoes what it wrote and leaves the caller to undo the rest. Nothing is
     * sent here: the broadcast's send and the pinned destinations are acted on after the commit.
     *
     * @param  CheckedAnnouncement  $checked  The announcement, checked.
     * @param  ActedBy  $poster  Who posts it: a person, or an integration key.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the poster may not send the broadcast, given
     *                                                  locked; null where they may.
     * @return Announcement|Refusal A refusal with code `settingsNeeded`, `channelUnsupported`, `invalidArgument` or
     *                              `permissionMissing`, the broadcasts part's for a send it does not order, and
     *                              `unavailable` when the list of the members in good standing is not
     *                              found in time.
     */
    public function write(CheckedAnnouncement $checked, ActedBy $poster, \Closure $allowed): Announcement|Refusal
    {
        $writing = $checked->writing;
        $startsAt = $checked->startsAt;
        $kept = $checked->pinRows;
        $now = $this->now();
        try {
            return $this->connections->connection()->transaction(function () use ($writing, $startsAt, $now, $poster, $allowed, $kept): Announcement {
                $broadcast = $writing->sends() ? $this->sentBroadcast($writing, $startsAt, $now, $poster, $allowed) : null;
                $announcement = new Announcement([
                    'title' => $writing->title,
                    'body' => $writing->body,
                    'starts_at' => $startsAt,
                    'ends_at' => $writing->endsAt->utc(),
                    'website_visibility' => $writing->websiteVisibility,
                    ...$this->keyColumns->columns($poster, 'announcements', 'posted'),
                    'broadcast_id' => $broadcast?->id,
                    'retired_at' => null,
                ]);
                $announcement->save();
                foreach ($kept as $row) {
                    (new AnnouncementPin(['announcement_id' => $announcement->id, ...$row, 'holding_id' => null]))->save();
                }

                return $announcement;
            });
        } catch (AnnouncementRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Change an announcement. While its broadcast's send has not started, a new title, body or start is carried
     * into the broadcast: its send canceled, its words written again and its send ordered again for the start,
     * now where the start has come, by the changer, who must still be allowed it. Once the send started the
     * words change on the homes alone, and what was sent, or is being sent, is left as it is. The start
     * changes only while the announcement is scheduled and its broadcast has not started.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  AnnouncementChange  $change  What changes.
     * @param  ActedBy  $changer  Who changes it: a person, or an integration key.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the changer may not send the broadcast, given
     *                                                  locked; null where they may.
     * @return Announcement|Refusal The announcement as it stands after; a refusal with code
     *                              `announcementEnded` once it has ended; `invalidArgument` for a start that may
     *                              not change, an end not after the start or in the past, or a short
     *                              version too long for a text; and those the broadcasts part gives for a send
     *                              it does not order again: `settingsNeeded`, `channelUnsupported`,
     *                              `invalidArgument` and `permissionMissing`. A refusal leaves the announcement
     *                              and its broadcast as they were.
     */
    public function change(Announcement $announcement, AnnouncementChange $change, ActedBy $changer, \Closure $allowed): Announcement|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($announcement, $change, $changer, $allowed): Announcement {
                $locked = $this->lock($announcement);
                $broadcast = $this->lockedBroadcast($locked);
                $now = $this->now();
                $status = $locked->status($now);
                if ($status === AnnouncementStatus::Ended) {
                    throw new AnnouncementRefused(new Refusal(RefusalCode::AnnouncementEnded, 'This announcement has ended, so it can\'t be changed.', 'The announcement has ended, by its end or by being retired.'));
                }
                $waiting = $status === AnnouncementStatus::Scheduled && ($broadcast === null || $broadcast->started_at === null);
                if ($change->startsAt !== null && ! $waiting) {
                    throw new AnnouncementRefused(StandardRefusals::invalidArgument(['startsAt' => 'The start has passed, so it can\'t be changed.'], 'The start changes only while the announcement is scheduled and its broadcast has not started.'));
                }
                $startsAt = $change->startsAt ?? $locked->starts_at;
                $endsAt = $change->endsAt ?? $locked->ends_at;
                if ($change->endsAt !== null && $endsAt->lessThanOrEqualTo($now)) {
                    throw new AnnouncementRefused(StandardRefusals::invalidArgument(['endsAt' => 'The end must be in the future.'], 'The end comes after now.'));
                }
                if ($endsAt->lessThanOrEqualTo($startsAt)) {
                    throw new AnnouncementRefused(StandardRefusals::invalidArgument(
                        $change->endsAt !== null ? ['endsAt' => self::END_BEFORE_START] : ['startsAt' => 'The start must come before the end.'],
                        'The end comes after the start.',
                    ));
                }
                $locked->fill(array_filter([
                    'title' => $change->title,
                    'body' => $change->body,
                    'website_visibility' => $change->websiteVisibility,
                    'starts_at' => $change->startsAt?->utc(),
                    'ends_at' => $change->endsAt?->utc(),
                ], static fn (mixed $value): bool => $value !== null));
                // Whatever the announcement's status, a broadcast whose send waits under its lock goes with the
                // words as they now stand.
                if ($broadcast !== null && $broadcast->status() === BroadcastStatus::Scheduled && $locked->isDirty(['title', 'body', 'starts_at'])) {
                    $this->carry($locked, $broadcast, $now, $changer, $allowed);
                }
                if ($locked->isDirty()) {
                    $locked->save();
                }

                return $locked;
            });
        } catch (AnnouncementRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Retire an announcement: it ends at once, and is kept on record with its broadcast. A send of its broadcast that
     * has not started, read under the broadcast's lock, is canceled, so the broadcast is a draft again and nothing
     * is sent. One ended already, by its end or retired, is answered as it is, its broadcast's send that has not
     * started canceled all the same.
     *
     * @param  Announcement  $announcement  The announcement.
     * @return Announcement The announcement, ended.
     */
    public function retire(Announcement $announcement): Announcement
    {
        return $this->connections->connection()->transaction(function () use ($announcement): Announcement {
            $locked = $this->lock($announcement);
            $broadcast = $this->lockedBroadcast($locked);
            $now = $this->now();
            if ($broadcast !== null) {
                $this->cancelNotStarted($broadcast);
            }
            if ($locked->status($now) === AnnouncementStatus::Ended) {
                return $locked;
            }
            $locked->retired_at = $now;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Whether a broadcast whose send is due sends an announcement that has ended, by its end or retired, so that
     * its send is not to start. Where it does, a send not started is canceled, under the announcement's lock
     * and then the broadcast's, so the broadcast is a draft again and nothing is sent.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    public function stopsSendOfEnded(Broadcast $broadcast): bool
    {
        $announcement = Announcement::query()->where('broadcast_id', $broadcast->id)->first();
        if ($announcement === null) {
            return false;
        }

        return $this->connections->connection()->transaction(function () use ($announcement): bool {
            $locked = $this->lock($announcement);
            if ($locked->status($this->now()) !== AnnouncementStatus::Ended) {
                return false;
            }
            $broadcast = $this->lockedBroadcast($locked);
            if ($broadcast !== null) {
                $this->cancelNotStarted($broadcast);
            }

            return true;
        });
    }

    /**
     * Whether a broadcast sends an announcement, so that the broadcasts' own operations leave it to the announcement.
     * The link is made with the broadcast, in one transaction, and never moves.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     */
    public function holds(Broadcast $broadcast): bool
    {
        return Announcement::query()->where('broadcast_id', $broadcast->id)->exists();
    }

    /**
     * The refusal of a broadcast's own operation on a broadcast that sends an announcement.
     */
    public static function broadcastHeld(): Refusal
    {
        return new Refusal(RefusalCode::BroadcastOfAnnouncement, 'This broadcast sends an announcement. Change or retire the announcement instead.', 'The broadcast belongs to an announcement and is written, sent and canceled only through it.');
    }

    /**
     * An announcement by its public id; null for none.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Announcement
    {
        return Announcement::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the announcements, the newest start first.
     *
     * @param  PageRequest  $request  The page asked for.
     * @param  ?AnnouncementStatus  $status  Only those that stand so; null for all.
     * @param  bool  $retired  Only the retired ones; false for those not retired.
     * @param  bool  $everyoneOnly  Only those shown to everyone on the website.
     * @return Page<Announcement>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $request, ?AnnouncementStatus $status, bool $retired, bool $everyoneOnly): Page|Refusal
    {
        /** @var Page<Announcement>|Refusal */
        return $this->pager->page($this->listQuery($status, $retired, $everyoneOnly), $request);
    }

    /**
     * An announcement's place in the list as {@see self::page()} gives it, from the same query: the
     * announcements on either side, its place and the total. One the filters do not keep holds its place by
     * its start and its row key and is not in the list.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  ?AnnouncementStatus  $status  Only those that stand so; null for all.
     * @param  bool  $retired  Only the retired ones; false for those not retired.
     * @param  bool  $everyoneOnly  Only those shown to everyone on the website.
     * @return Neighbors<Announcement>
     */
    public function neighbors(Announcement $announcement, ?AnnouncementStatus $status, bool $retired, bool $everyoneOnly): Neighbors
    {
        /** @var Neighbors<Announcement> */
        return $this->pager->neighbors($this->listQuery($status, $retired, $everyoneOnly), $announcement);
    }

    /**
     * The list of announcements, as a page of it and an announcement's neighbors both read it: the newest
     * start first, then the newest made, a total order of columns that hold no null. Where each stands is
     * {@see Announcement::status()}'s rule, kept here as query conditions.
     *
     * @param  ?AnnouncementStatus  $status  Only those that stand so; null for all.
     * @param  bool  $retired  Only the retired ones; false for those not retired.
     * @param  bool  $everyoneOnly  Only those shown to everyone on the website.
     * @return Builder<Model> The pager takes any model's query.
     */
    private function listQuery(?AnnouncementStatus $status, bool $retired, bool $everyoneOnly): Builder
    {
        $now = $this->now();
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Announcement::query()->orderByDesc('starts_at')->orderByDesc('id');
        $retired ? $query->whereNotNull('retired_at') : $query->whereNull('retired_at');
        match ($status) {
            null => null,
            AnnouncementStatus::Scheduled => $query->whereNull('retired_at')->where('starts_at', '>', $now),
            AnnouncementStatus::Current => $query->whereNull('retired_at')->where('starts_at', '<=', $now)->where('ends_at', '>', $now),
            AnnouncementStatus::Ended => $query->where(static function (Builder $ended) use ($now): void {
                $ended->whereNotNull('retired_at')->orWhere('ends_at', '<=', $now);
            }),
        };
        if ($everyoneOnly) {
            $query->where('website_visibility', AnnouncementWebsiteVisibility::Everyone->value);
        }

        return $query;
    }

    /**
     * The refusal of the first destination its transport does not list now; null where each is listed.
     * Asked before anything is made, since a transport is asked over the network.
     *
     * @param  AnnouncementWriting  $writing  The announcement.
     * @param  array<string, list<MessageDestination>|Refusal>  $listings  What each transport listed, by its
     *                                                                     public id, asked once and kept for
     *                                                                     the next check.
     */
    private function findUnlistedDestination(AnnouncementWriting $writing, array &$listings): ?Refusal
    {
        foreach ($writing->destinations as $index => $destination) {
            $destinations = $this->listing($destination->pluginId, $listings);
            if ($destinations instanceof Refusal) {
                return $destinations->code === RefusalCode::Unavailable ? $destinations : new Refusal(RefusalCode::UnknownReference, 'One of the destinations is at no messaging plugin that is on and posts to it.', 'Each destination names a message transport that is on and posts to a destination.', ["destinations.{$index}.pluginId" => 'No such transport posts to a destination.']);
            }
            if (! in_array($destination->destination, array_map(static fn (MessageDestination $one): string => $one->id, $destinations), true)) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the destinations is not one its messaging plugin lists. Choose it again from the list.', 'The transport does not list this destination now.', ["destinations.{$index}.destination" => 'The transport does not list this destination.']);
            }
        }

        return null;
    }

    /**
     * The ticks of the pinned destinations, each listed now with the most characters it holds, with the name
     * listed and its transport's row key; or the refusal of the first that is not. Asked before anything is
     * made, since a transport is asked over the network.
     *
     * @param  AnnouncementWriting  $writing  The announcement.
     * @param  array<string, list<MessageDestination>|Refusal>  $listings  What each transport listed, by its
     *                                                                     public id, asked once.
     * @return list<array{plugin_id: int, destination: string, name: string}>|Refusal A refusal with code
     *                                                                                `unknownReference` naming
     *                                                                                the destination, and
     *                                                                                `unavailable` when a
     *                                                                                transport cannot list now.
     */
    private function pinRows(AnnouncementWriting $writing, array &$listings): array|Refusal
    {
        if ($writing->pinnedDestinations === []) {
            return [];
        }
        $records = PluginRecord::query()->whereIn('public_id', array_map(static fn (TransportDestination $destination): string => $destination->pluginId->value, $writing->pinnedDestinations))->pluck('id', 'public_id')->all();
        $rows = [];
        foreach ($writing->pinnedDestinations as $index => $destination) {
            $destinations = $this->listing($destination->pluginId, $listings);
            if ($destinations instanceof Refusal && $destinations->code === RefusalCode::Unavailable) {
                return $destinations;
            }
            $found = null;
            foreach ($destinations instanceof Refusal ? [] : $destinations as $one) {
                $found = $one->id === $destination->destination && $one->descriptionMaxLength !== null ? $one : $found;
            }
            $record = $records[$destination->pluginId->value] ?? null;
            if ($found === null || $record === null) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the destinations is not one its messaging plugin can keep an announcement in. Choose it again from the list.', 'The transport does not list this destination now with a pinMaxLength.', ["pinnedDestinations.{$index}.destination" => 'The plugin does not list this destination as one it keeps an announcement in.']);
            }
            $rows[] = ['plugin_id' => (int) $record, 'destination' => $found->id, 'name' => $found->name];
        }

        return $rows;
    }

    /**
     * The destinations a transport lists now, asked once for a post.
     *
     * @param  PublicId  $pluginId  The transport.
     * @param  array<string, list<MessageDestination>|Refusal>  $listings  What each transport listed, by its
     *                                                                     public id.
     * @return list<MessageDestination>|Refusal As {@see PostDestinations::list()}.
     */
    private function listing(PublicId $pluginId, array &$listings): array|Refusal
    {
        if (! array_key_exists($pluginId->value, $listings)) {
            $listings[$pluginId->value] = $this->destinations->list($pluginId);
        }

        return $listings[$pluginId->value];
    }

    /**
     * Make the announcement's one broadcast and order its send for the start.
     *
     * @param  AnnouncementWriting  $writing  The announcement and its ticks.
     * @param  CarbonImmutable  $startsAt  Its start.
     * @param  CarbonImmutable  $now  The time now.
     * @param  ActedBy  $poster  Who makes and orders it.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the poster may not send it, given locked; null where they may.
     *
     * @throws AnnouncementRefused When the broadcasts part refuses to make it or to order its send.
     */
    private function sentBroadcast(AnnouncementWriting $writing, CarbonImmutable $startsAt, CarbonImmutable $now, ActedBy $poster, \Closure $allowed): Broadcast
    {
        $channels = $writing->destinations === [] ? $writing->channels : [...$writing->channels, BroadcastChannel::ChatChannel];
        $broadcast = $this->broadcasts->create(new BroadcastWriting(
            $writing->title,
            new BroadcastLongVersion($writing->title, $writing->body),
            AnnouncementText::short($writing->title, $writing->body),
            $channels,
            [$this->membersList()->public_id],
            $writing->destinations,
        ), $poster);
        if ($broadcast instanceof Refusal) {
            throw new AnnouncementRefused($broadcast);
        }

        return $this->orderedFor($broadcast, $startsAt, $now, $poster, $allowed);
    }

    /**
     * Bring a broadcast whose send waits for the start into line with the announcement as it now stands: its
     * send canceled, its name, subject and versions written again, and its send ordered again for the start.
     *
     * @param  Announcement  $announcement  The announcement, locked, with its change filled in and unsaved.
     * @param  Broadcast  $broadcast  Its broadcast, locked, its send ordered and not started.
     * @param  CarbonImmutable  $now  The time now.
     * @param  ActedBy  $changer  Who orders it again.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the changer may not send it, given locked; null
     *                                                  where they may.
     *
     * @throws AnnouncementRefused When the short version is too long for a text or a post the broadcast carries,
     *                             or the broadcasts part refuses a step.
     */
    private function carry(Announcement $announcement, Broadcast $broadcast, CarbonImmutable $now, ActedBy $changer, \Closure $allowed): void
    {
        $short = AnnouncementText::short($announcement->title, $announcement->body);
        $channels = $broadcast->channels();
        if ((in_array(BroadcastChannel::Text, $channels, true) || in_array(BroadcastChannel::ChatChannel, $channels, true)) && mb_strlen($short) > BroadcastWriting::SHORT_MAX) {
            throw new AnnouncementRefused(StandardRefusals::invalidArgument(['body' => AnnouncementText::SHORT_TOO_LONG], 'The title and the body together are longer than a broadcast\'s short version.'));
        }
        $canceled = $this->broadcasts->cancelSend($broadcast);
        $changed = $canceled instanceof Refusal ? $canceled : $this->broadcasts->change($canceled, new BroadcastChange(
            name: $announcement->title,
            changesLongVersion: true,
            longVersion: new BroadcastLongVersion($announcement->title, $announcement->body),
            changesShortVersion: true,
            shortBody: $short,
        ));
        if ($changed instanceof Refusal) {
            throw new AnnouncementRefused($changed);
        }
        $this->orderedFor($changed, $announcement->starts_at, $now, $changer, $allowed);
    }

    /**
     * Cancel a broadcast's send that has not started, so it is a draft again. A send started or none ordered is
     * left as it is.
     *
     * @param  Broadcast  $broadcast  The broadcast, locked.
     */
    private function cancelNotStarted(Broadcast $broadcast): void
    {
        if ($broadcast->status() !== BroadcastStatus::Scheduled) {
            return;
        }
        $canceled = $this->broadcasts->cancelSend($broadcast);
        if ($canceled instanceof Refusal) {
            throw new \LogicException('A send that has not started is always canceled: '.$canceled->devMessage);
        }
    }

    /**
     * Order a broadcast's send for an announcement's start: now where the start is not to come, else at it. A
     * refusal that names the broadcast's `sendAt` names the announcement's `startsAt` in its destination.
     *
     * @param  Broadcast  $broadcast  The broadcast.
     * @param  CarbonImmutable  $startsAt  The announcement's start.
     * @param  CarbonImmutable  $now  The time now.
     * @param  ActedBy  $orderedBy  Who orders it.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the caller may not send it, given locked; null where they may.
     *
     * @throws AnnouncementRefused When the broadcasts part refuses to order it.
     */
    private function orderedFor(Broadcast $broadcast, CarbonImmutable $startsAt, CarbonImmutable $now, ActedBy $orderedBy, \Closure $allowed): Broadcast
    {
        $ordered = $startsAt->greaterThan($now) ? $this->orders->orderAt($broadcast, $startsAt, $orderedBy, $allowed) : $this->orders->orderNow($broadcast, $orderedBy, $allowed);
        if ($ordered instanceof Refusal) {
            throw new AnnouncementRefused(self::startNamed($ordered));
        }

        return $ordered;
    }

    /**
     * The computed list of the members in good standing, in this system's charge and in use: found, or made
     * now, once, under a lock that two posts at once wait on.
     *
     * @throws AnnouncementRefused When the lock is not taken in time, or the list cannot be made, which a set
     *                             that names no record never gives.
     */
    private function membersList(): MailingList
    {
        if (! $this->locks->acquireForTransaction(self::LIST_LOCK, self::LIST_LOCK_WAIT_SECONDS)) {
            throw new AnnouncementRefused(new Refusal(RefusalCode::Unavailable, 'Another announcement is being posted. Try again in a moment.', 'The lock on the list of the members in good standing was not taken in time.'));
        }
        $found = MailingList::query()
            ->where('type', MailingListType::Computed->value)
            ->where('people_set', PeopleSetKey::GoodStanding->value)
            ->whereNull('people_set_record')
            ->where('in_charge', MailingListCharge::System->value)
            ->whereNull('retired_at')
            ->orderBy('id')
            ->first();
        if ($found instanceof MailingList) {
            return $found;
        }
        $made = $this->lists->create(new MailingListWriting(self::LIST_NAME, '', MailingListType::Computed, new PeopleSetChoice(PeopleSetKey::GoodStanding), false));
        if ($made instanceof Refusal) {
            throw new AnnouncementRefused($made);
        }

        return $made;
    }

    /**
     * The announcement's row, locked until the caller's transaction ends.
     *
     * @param  Announcement  $announcement  The announcement.
     */
    private function lock(Announcement $announcement): Announcement
    {
        return Announcement::query()->whereKey($announcement->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * A refusal of the broadcasts part, as the announcement's caller is answered it: one that names the broadcast's
     * `sendAt` names the announcement's `startsAt` in its destination, which is the field the caller sent; any
     * other is answered as it is.
     *
     * @param  Refusal  $refusal  The broadcasts part's refusal.
     */
    public static function startNamed(Refusal $refusal): Refusal
    {
        if ($refusal->code !== RefusalCode::InvalidArgument || ! array_key_exists('sendAt', $refusal->fields)) {
            return $refusal;
        }
        $fields = $refusal->fields;
        $fields['startsAt'] = $fields['sendAt'];
        unset($fields['sendAt']);

        return StandardRefusals::invalidArgument($fields, $refusal->devMessage);
    }

    /**
     * The announcement's broadcast's row, locked until the caller's transaction ends, after the announcement's;
     * null where it has none.
     *
     * @param  Announcement  $announcement  The announcement, locked.
     */
    private function lockedBroadcast(Announcement $announcement): ?Broadcast
    {
        return $announcement->broadcast_id === null ? null : Broadcast::query()->whereKey($announcement->broadcast_id)->lockForUpdate()->firstOrFail();
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
