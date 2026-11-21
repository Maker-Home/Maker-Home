<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Contracts\Capabilities\MessagePlace;
use App\Contracts\NamedLock;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Blasts\BlastChannel;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Announcements\Announcement;
use App\Models\Blasts\Blast;
use App\Models\MailingLists\MailingList;
use App\Services\Blasts\BlastBook;
use App\Services\Blasts\BlastSendOrders;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\MailingLists\MailingListBook;
use App\Services\Notifications\PostPlaces;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementRefused;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Blasts\BlastLongVersion;
use App\Support\Blasts\BlastWriting;
use App\Support\MailingLists\MailingListWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The announcements (docs/design.md MSG-12): the one place an announcement is posted, changed, retired, found
 * and listed. Each write is audited, in one transaction, with the announcement's row locked for a change or
 * a retire.
 *
 * Posting sends it once. Where a tick other than the website is set, one blast carries it, made and ordered
 * now by the blasts part's own code in the same transaction as the announcement: its title as the blast's name
 * and subject, its body as the long version, and the title and body as the short version, to the computed
 * list of the members in good standing, by the channels ticked and to the places ticked. Who it reaches, the
 * unsubscribes, the do-not-send list, consent to texts and the pace are the blast's; nothing here holds a
 * recipient, sends or calls a transport. A step the blasts part refuses rolls the announcement back with
 * the blast, so a refusal leaves nothing. A repeat of the call is the idempotency key's, which answers the
 * first result.
 *
 * Changing it changes its title and body on the homes; what was sent stays sent. Retiring it takes it off
 * the homes, and it stays on record with its blast.
 */
final readonly class AnnouncementBook
{
    /** The lock under which the list of the members in good standing is found or made once. */
    private const string LIST_LOCK = 'announcements.membersList';

    /** How long a post waits for another to find or make the list, in seconds. */
    private const float LIST_LOCK_WAIT_SECONDS = 10.0;

    /** The name the list of the members in good standing is made with. */
    private const string LIST_NAME = 'Members in good standing';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each write runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the announcements.
     * @param  ClockInterface  $clock  When an announcement is retired.
     * @param  KeyColumns  $keyColumns  Writes who posted it.
     * @param  NamedLock  $locks  Holds the list of the members in good standing to one.
     * @param  MailingListBook  $lists  Makes that list.
     * @param  BlastBook  $blasts  Makes the blast.
     * @param  BlastSendOrders  $orders  Judges and orders its send.
     * @param  PostPlaces  $places  The places each transport ticked lists now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private ClockInterface $clock,
        private KeyColumns $keyColumns,
        private NamedLock $locks,
        private MailingListBook $lists,
        private BlastBook $blasts,
        private BlastSendOrders $orders,
        private PostPlaces $places,
    ) {}

    /**
     * Post an announcement, and send it where it is ticked.
     *
     * @param  AnnouncementWriting  $writing  The announcement and its ticks.
     * @param  ActedBy  $poster  Who posts it: a person, or an integration key.
     * @param  \Closure(Blast): ?Refusal  $allowed  Why the poster may not send the blast, given locked; null where they may.
     * @return Announcement|Refusal A refusal with code `unknownReference` naming the field for a shared place
     *                              its transport does not list, or at no transport on that posts to one;
     *                              `unavailable` when a transport cannot list its places now; and those the
     *                              blasts part gives for a send it does not order: `settingsNeeded`,
     *                              `noWorkingChannel`, `malformed` and `permissionMissing`.
     */
    public function post(AnnouncementWriting $writing, ActedBy $poster, \Closure $allowed): Announcement|Refusal
    {
        $listed = $this->unlistedPlace($writing);
        if ($listed !== null) {
            return $listed;
        }
        try {
            return $this->connections->connection()->transaction(function () use ($writing, $poster, $allowed): Announcement {
                $blast = $writing->sends() ? $this->sentBlast($writing, $poster, $allowed) : null;
                $announcement = new Announcement([
                    'title' => $writing->title,
                    'body' => $writing->body,
                    'on_website' => $writing->onWebsite,
                    ...$this->keyColumns->columns($poster, 'announcements', 'posted'),
                    'blast_id' => $blast?->id,
                    'retired_at' => null,
                ]);
                $announcement->save();

                return $announcement;
            });
        } catch (AnnouncementRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Change an announcement's title, its body or both, on the homes. What was sent stays sent.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  ?string  $title  Its new title; null to keep it.
     * @param  ?string  $body  Its new body; null to keep it.
     * @return Announcement The announcement as it stands after.
     */
    public function change(Announcement $announcement, ?string $title, ?string $body): Announcement
    {
        return $this->connections->connection()->transaction(function () use ($announcement, $title, $body): Announcement {
            $locked = $this->lock($announcement);
            if ($title !== null) {
                $locked->title = $title;
            }
            if ($body !== null) {
                $locked->body = $body;
            }
            if ($locked->isDirty()) {
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * Retire an announcement: off the homes, kept on record with its blast. One retired already is
     * answered as it is.
     *
     * @param  Announcement  $announcement  The announcement.
     * @return Announcement The announcement, retired.
     */
    public function retire(Announcement $announcement): Announcement
    {
        return $this->connections->connection()->transaction(function () use ($announcement): Announcement {
            $locked = $this->lock($announcement);
            if ($locked->retired_at === null) {
                $locked->retired_at = CarbonImmutable::instance($this->clock->now())->utc();
                $locked->save();
            }

            return $locked;
        });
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
     * One page of the announcements, the newest first.
     *
     * @param  PageRequest  $request  The page asked for.
     * @param  ?AnnouncementStatus  $status  Only those that stand so; null for all.
     * @param  bool  $websiteOnly  Only those the website shows.
     * @return Page<Announcement>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $request, ?AnnouncementStatus $status, bool $websiteOnly): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Announcement::query()->orderByDesc('id');
        match ($status) {
            null => null,
            AnnouncementStatus::Current => $query->whereNull('retired_at'),
            AnnouncementStatus::Retired => $query->whereNotNull('retired_at'),
        };
        if ($websiteOnly) {
            $query->where('on_website', true);
        }

        /** @var Page<Announcement>|Refusal */
        return $this->pager->page($query, $request);
    }

    /**
     * The refusal of the first shared place its transport does not list now; null where each is listed.
     * Asked before anything is made, since a transport is asked over the network.
     *
     * @param  AnnouncementWriting  $writing  The announcement.
     */
    private function unlistedPlace(AnnouncementWriting $writing): ?Refusal
    {
        $listed = [];
        foreach ($writing->places as $index => $place) {
            $key = $place->pluginId->value;
            if (! array_key_exists($key, $listed)) {
                $places = $this->places->of($place->pluginId);
                if ($places instanceof Refusal) {
                    return $places->code === RefusalCode::Unavailable ? $places : new Refusal(RefusalCode::UnknownReference, 'One of the places is at no messaging plugin that is on and posts to it.', 'Each shared place names a message transport that is on and posts to a shared place.', ["sharedPlaces.{$index}.pluginId" => 'No such transport posts to a shared place.']);
                }
                $listed[$key] = array_map(static fn (MessagePlace $one): string => $one->place, $places);
            }
            if (! in_array($place->place, $listed[$key], true)) {
                return new Refusal(RefusalCode::UnknownReference, 'One of the places is not one its messaging plugin lists. Choose it again from the list.', 'The transport does not list this place now.', ["sharedPlaces.{$index}.place" => 'The transport does not list this place.']);
            }
        }

        return null;
    }

    /**
     * Make the announcement's one blast and order its send now.
     *
     * @param  AnnouncementWriting  $writing  The announcement and its ticks.
     * @param  ActedBy  $poster  Who makes and orders it.
     * @param  \Closure(Blast): ?Refusal  $allowed  Why the poster may not send it, given locked; null where they may.
     *
     * @throws AnnouncementRefused When the blasts part refuses to make it or to order its send.
     */
    private function sentBlast(AnnouncementWriting $writing, ActedBy $poster, \Closure $allowed): Blast
    {
        $channels = $writing->places === [] ? $writing->channels : [...$writing->channels, BlastChannel::ChatChannel];
        $blast = $this->blasts->create(new BlastWriting(
            $writing->title,
            new BlastLongVersion($writing->title, $writing->body),
            AnnouncementText::short($writing->title, $writing->body),
            $channels,
            [$this->membersList()->public_id],
            $writing->places,
        ), $poster);
        $ordered = $blast instanceof Refusal ? $blast : $this->orders->orderNow($blast, $poster, $allowed);
        if ($ordered instanceof Refusal) {
            throw new AnnouncementRefused($ordered);
        }

        return $ordered;
    }

    /**
     * The computed list of the members in good standing, in this system's charge and in use: found, or made
     * now, once, under a lock that two posts at once wait on.
     *
     * @throws AnnouncementRefused When the lock is not taken in time, or the list cannot be made, which a set that names no record never gives.
     */
    private function membersList(): MailingList
    {
        if (! $this->locks->takeForTransaction(self::LIST_LOCK, self::LIST_LOCK_WAIT_SECONDS)) {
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
}
