<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Contracts\Authorizer;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Announcements\Announcement as AnnouncementResource;
use App\Http\Resources\Reference;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The answer for an announcement (docs/design.md MSG-12), and who may read which. A visitor reads a current
 * announcement shown to everyone on the website; anyone signed in, a person or an integration key, reads
 * every current one; a caller who reads every broadcast reads every one, scheduled and ended among them, and is
 * given who posted it, its broadcast, when it was retired and its persistent places, each with where it stands
 * there. A page is answered in a fixed number of statements however many it holds, and for a caller who is
 * given none of those, in none.
 */
final readonly class AnnouncementResources
{
    /**
     * @param  Authorizer  $permissions  Whether the caller reads every broadcast.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  IntegrationKeyService  $keys  The id of the integration key that posted one.
     * @param  ClockInterface  $clock  The time now, at which each stands.
     * @param  PersistentPlaceStates  $persistentPlaces  Where each stands at its persistent places.
     */
    public function __construct(
        private Authorizer $permissions,
        private PersonMentions $mentions,
        private IntegrationKeyService $keys,
        private ClockInterface $clock,
        private PersistentPlaceStates $persistentPlaces,
    ) {}

    /**
     * Whether a caller reads every announcement, scheduled and ended among them, and what a broadcast reader is given of each.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsAll(Caller $caller): bool
    {
        return ! $caller->isNobody() && $this->permissions->checkAllRecords($caller, Permission::MessagesBroadcastView) === true;
    }

    /**
     * Whether a caller reads an announcement now: a reader of every broadcast every one; anyone else a current
     * one alone, and a visitor only one shown to everyone. The one rule of the read, the list's filter and
     * the check of a write's If-Match.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  bool  $signedIn  Whether the caller is somebody signed in, a person or a key, and not a visitor.
     * @param  bool  $readsAll  Whether the caller reads every announcement ({@see readsAll()}).
     */
    public function reads(Announcement $announcement, bool $signedIn, bool $readsAll): bool
    {
        return $readsAll || ($announcement->status($this->now()) === AnnouncementStatus::Current
            && ($signedIn || $announcement->website_visibility === AnnouncementWebsiteVisibility::Everyone));
    }

    /**
     * The answer for one announcement.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  Caller  $caller  Who is asking.
     */
    public function one(Announcement $announcement, Caller $caller): AnnouncementResource
    {
        return $this->of([$announcement], $caller, $this->readsAll($caller))[0];
    }

    /**
     * The answers for some announcements, in their order.
     *
     * @param  list<Announcement>  $announcements  The announcements.
     * @param  Caller  $caller  Who is asking.
     * @param  bool  $readsAll  Whether the caller reads every broadcast, and so is given who posted each and its persistent places.
     * @return list<AnnouncementResource>
     */
    public function of(array $announcements, Caller $caller, bool $readsAll): array
    {
        $posters = [];
        $postingKeys = [];
        $broadcasts = [];
        $shown = static fn (Person $person): bool => false;
        $now = $this->now();
        $persistent = [];
        if ($readsAll) {
            $keys = array_values(array_unique(array_filter(array_map(static fn (Announcement $one): ?int => $one->posted_by_person_id, $announcements))));
            $posters = $keys === [] ? [] : Person::query()->whereIn('id', $keys)->get()->keyBy('id')->all();
            $postingKeys = $this->keys->referencesOf(array_map(static fn (Announcement $one): ?int => $one->posted_by_integration_key_id, $announcements));
            $broadcastKeys = array_values(array_filter(array_map(static fn (Announcement $one): ?int => $one->broadcast_id, $announcements)));
            $broadcasts = $broadcastKeys === [] ? [] : Broadcast::query()->whereIn('id', $broadcastKeys)->get(['id', 'public_id'])->keyBy('id')->all();
            $shown = $this->mentions->givenTo($caller);
            $persistent = $this->persistentPlaces->getByAnnouncement($announcements, $now);
        }
        $resources = [];
        foreach ($announcements as $announcement) {
            $poster = $announcement->posted_by_person_id === null ? null : ($posters[$announcement->posted_by_person_id] ?? null);
            $broadcast = $announcement->broadcast_id === null ? null : ($broadcasts[$announcement->broadcast_id] ?? null);
            $resources[] = new AnnouncementResource(
                $announcement->publicId(),
                $announcement->title,
                $announcement->body,
                $announcement->status($now),
                $announcement->starts_at,
                $announcement->ends_at,
                $announcement->website_visibility,
                $announcement->created_at,
                $poster instanceof Person && $shown($poster) ? Reference::of($poster) : null,
                $postingKeys[$announcement->posted_by_integration_key_id ?? 0] ?? null,
                $broadcast instanceof Broadcast ? $broadcast->publicId() : null,
                $announcement->retired_at,
                $persistent[$announcement->id] ?? [],
            );
        }

        return $resources;
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
