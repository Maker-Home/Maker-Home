<?php

declare(strict_types=1);

namespace App\Http\Resources\Announcements;

use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Announcements\AnnouncementWebsiteVisibility;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\Derived;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An announcement, as the API gives it (docs/design.md MSG-12): one shape for its read, a row of its list
 * and every write to it. Its title and body are an admin's, the body with the documents' marks, which a
 * client draws as its own markup. It is shown from its start to its end, and where it stands is worked out
 * from them at each read. Who posted it, the broadcast that sent it beyond the homes, when it was retired and the
 * persistent places it is kept in, each with where it stands there, are given only to a caller who reads
 * every broadcast; where its broadcast went, and how each place a post went to stands, are that broadcast's read.
 */
final readonly class Announcement
{
    /**
     * @param  PublicId  $id  The announcement's id.
     * @param  string  $title  Its title, one line.
     * @param  string  $body  Its body, plain text with the documents' marks, but no file or picture.
     * @param  AnnouncementStatus  $status  Where it stands now, worked out at each read: scheduled before its start, current from its start until its end, and ended at its end or once it is retired.
     * @param  \DateTimeInterface  $startsAt  When it is first shown, and sent where it was ticked.
     * @param  \DateTimeInterface  $endsAt  When it is no longer shown, unless it was retired before.
     * @param  AnnouncementWebsiteVisibility  $websiteVisibility  Who sees it on the website while it is current. Every home of a person signed in shows it while it is current.
     * @param  \DateTimeInterface  $postedAt  When it was posted.
     * @param  ?PersonSummary  $postedBy  Who posted it; null where the caller may not see their name, or where an integration key posted it.
     * @param  ?PublicId  $postedByIntegrationKeyId  The integration key that posted it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     * @param  ?PublicId  $broadcastId  The broadcast that sent it by email, by text or to shared places, which tells where it went and how each place stands; null where it went to the homes alone.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired, which ended it at once; null where it was not.
     * @param  list<AnnouncementPersistentPlace>  $persistentPlaces  The persistent places it is kept in from its start to its end, such as a channel's description, in the order they were chosen, each with where it stands there; none where none was chosen.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public string $body,
        #[Derived] public AnnouncementStatus $status,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public AnnouncementWebsiteVisibility $websiteVisibility,
        public \DateTimeInterface $postedAt,
        #[ShownWith(Permission::MessagesBroadcastView)] public ?PersonSummary $postedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $postedByIntegrationKeyId,
        #[ShownWith(Permission::MessagesBroadcastView)] public ?PublicId $broadcastId,
        #[ShownWith(Permission::MessagesBroadcastView)] public ?\DateTimeInterface $retiredAt,
        /** @var list<AnnouncementPersistentPlace> The persistent places it is kept in from its start to its end, each with where it stands there. */
        #[ShownWith(Permission::MessagesBroadcastView)] public array $persistentPlaces = [],
    ) {}
}
