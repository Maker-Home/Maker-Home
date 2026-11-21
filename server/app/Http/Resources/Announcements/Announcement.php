<?php

declare(strict_types=1);

namespace App\Http\Resources\Announcements;

use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An announcement, as the API gives it (docs/design.md MSG-12): one shape for its read, a row of its list
 * and every write to it. Its title and body are an admin's, the body with the documents' marks, which a
 * client draws as its own markup. Who posted it, the blast that sent it beyond the homes and when it was
 * retired are given only to a caller who reads every blast; where it went and how each place stands are
 * that blast's read.
 */
final readonly class Announcement
{
    /**
     * @param  PublicId  $id  The announcement's id.
     * @param  string  $title  Its title, one line.
     * @param  string  $body  Its body, plain text with the documents' marks, but no file or picture.
     * @param  AnnouncementStatus  $status  Whether it is current or retired, worked out from when it was retired.
     * @param  bool  $onWebsite  Whether the visitors' home shows it too. Every home of a person signed in shows it while it is current.
     * @param  \DateTimeInterface  $postedAt  When it was posted.
     * @param  ?PersonSummary  $postedBy  Who posted it; null where the caller may not see their name, or where an integration key posted it.
     * @param  ?PublicId  $postedByIntegrationKeyId  The integration key that posted it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     * @param  ?PublicId  $blastId  The blast that sent it by email, by text or to shared places, which tells where it went and how each place stands; null where it went to the homes alone.
     * @param  ?\DateTimeInterface  $retiredAt  When it was taken off the homes; null while it is current.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public string $body,
        public AnnouncementStatus $status,
        public bool $onWebsite,
        public \DateTimeInterface $postedAt,
        #[ShownWith(Permission::MessagesBlastView)] public ?PersonSummary $postedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $postedByIntegrationKeyId,
        #[ShownWith(Permission::MessagesBlastView)] public ?PublicId $blastId,
        #[ShownWith(Permission::MessagesBlastView)] public ?\DateTimeInterface $retiredAt,
    ) {}
}
