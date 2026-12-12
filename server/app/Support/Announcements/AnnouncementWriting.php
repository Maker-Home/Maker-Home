<?php

declare(strict_types=1);

namespace App\Support\Announcements;

use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Support\Notifications\TransportDestination;
use Carbon\CarbonImmutable;

/**
 * An announcement as an admin posts it (docs/design.md MSG-12): its title and body, its start and end, who
 * sees it on the website, and the ticks of where else it goes: email and text to the members in good
 * standing and each destination a post goes to, sent at its start, and each pinned destination it is kept in
 * from its start to its end. The homes of everyone signed in show it while it is current.
 */
final readonly class AnnouncementWriting
{
    /**
     * @param  string  $title  Its title, one line.
     * @param  string  $body  Its body, with the documents' marks, every line ended by a line feed.
     * @param  ?CarbonImmutable  $startsAt  When it is first shown and sent; null for the moment it is posted.
     * @param  CarbonImmutable  $endsAt  When it is no longer shown.
     * @param  AnnouncementWebsiteVisibility  $websiteVisibility  Who sees it on the website.
     * @param  list<BroadcastChannel>  $channels  Email or text or both, each once, in their fixed order; never a post, which its destinations say.
     * @param  list<TransportDestination>  $destinations  The destinations a post goes to.
     * @param  list<TransportDestination>  $pinnedDestinations  The pinned destinations it is kept in from its start to its end, each once.
     */
    public function __construct(
        public string $title,
        public string $body,
        public ?CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public AnnouncementWebsiteVisibility $websiteVisibility,
        public array $channels,
        public array $destinations,
        public array $pinnedDestinations = [],
    ) {}

    /**
     * Whether it is sent anywhere beyond the homes and the website, so a broadcast carries it. A pinned destination
     * is kept by a job of its own, and no broadcast carries it.
     */
    public function sends(): bool
    {
        return $this->channels !== [] || $this->destinations !== [];
    }
}
