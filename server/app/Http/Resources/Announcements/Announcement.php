<?php

declare(strict_types=1);

namespace App\Http\Resources\Announcements;

use App\Enums\Announcements\AnnouncementState;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Reference;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An announcement, as the API gives it (MSG-12): one shape for its read, a row of its list
 * and every write to it. Its title and body are an admin's, the body with the documents' marks, which a
 * client draws as its own markup. It is shown from its start to its end, and where it stands is worked out
 * from them at each read. Who posted it, the broadcast that sent it beyond the homes, when it was retired and the
 * pinned destinations it is kept in, each with where it stands there, are given only to a caller who reads
 * every broadcast; where its broadcast went, and how each place a post went to stands, are that broadcast's read.
 */
#[Example(['id' => 'Bs5kD8tL', 'title' => 'Shop closes early on Friday', 'body' => 'The shop closes early on Friday for a safety walk-through. Open again Saturday at 9 AM.', 'state' => 'current', 'startsAt' => '2030-05-01T13:00:00Z', 'endsAt' => '2030-05-04T04:00:00Z', 'websiteVisibility' => 'everyone', 'postedAt' => '2030-05-01T12:55:00Z', 'broadcastId' => 'Wd8fJ5kE', 'retiredAt' => null])]
final readonly class Announcement
{
    /**
     * @param  PublicId  $id  The announcement's id.
     * @param  string  $title  Its title, one line.
     * @param  string  $body  Its body, plain text with the documents' marks, but no file or picture.
     * @param  AnnouncementState  $state  Where it stands now, worked out at each read: scheduled before its start, current from its start until its end, and ended at its end or once it is retired.
     * @param  \DateTimeInterface  $startsAt  When it is first shown, and sent wherever ticked.
     * @param  \DateTimeInterface  $endsAt  When it stops being shown, unless it was retired before.
     * @param  AnnouncementWebsiteVisibility  $websiteVisibility  Who sees it on the website while it is current. Every home of a person signed in shows it while it is current.
     * @param  \DateTimeInterface  $postedAt  When it was posted.
     * @param  ?Reference  $postedBy  Who posted it; null to a caller not signed in, or where an integration key posted it.
     * @param  ?Reference  $postedByIntegrationKey  The integration key that posted it, where a key did; null where a person did.
     * @param  ?PublicId  $broadcastId  The broadcast that sent it by email, by text or to destinations, which tells where it went and how each place stands; null where it went to the homes alone.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired, which ended it at once; null for one not retired.
     * @param  list<AnnouncementPin>  $pinnedDestinations  The pinned destinations it is kept in from its start to its end, such as a channel's description, in the order they were chosen, each with where it stands there; none where none was chosen.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public string $body,
        #[Derived] public AnnouncementState $state,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public AnnouncementWebsiteVisibility $websiteVisibility,
        public \DateTimeInterface $postedAt,
        #[ShownWith(Permission::MessagesBroadcastView)] #[References('person')] public ?Reference $postedBy,
        #[References('integrationKey')] public ?Reference $postedByIntegrationKey,
        #[ShownWith(Permission::MessagesBroadcastView)] public ?PublicId $broadcastId,
        #[ShownWith(Permission::MessagesBroadcastView)] public ?\DateTimeInterface $retiredAt,
        /** @var list<AnnouncementPin> The pinned destinations it is kept in from its start to its end, each with where it stands there. */
        #[ShownWith(Permission::MessagesBroadcastView)] #[AtMost(AtMost::MOST_IN_RECORD)] public array $pinnedDestinations = [],
    ) {}
}
