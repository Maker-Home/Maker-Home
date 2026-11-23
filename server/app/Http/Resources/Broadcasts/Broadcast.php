<?php

declare(strict_types=1);

namespace App\Http\Resources\Broadcasts;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\MailingLists\MailingListSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\Derived;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A broadcast, as the API gives it (docs/design.md MSG-4, MSG-7, MSG-8): one shape for its read, a row of its
 * list and every write to it. Its words are an admin's, plain text, to be shown as written. A row of the
 * list leaves out its lists and its shared places.
 */
final readonly class Broadcast
{
    /**
     * @param  PublicId  $id  The broadcast's id.
     * @param  string  $name  What it is called, for the admins; no recipient reads it.
     * @param  BroadcastStatus  $status  Where it stands, worked out from its send.
     * @param  list<BroadcastChannel>  $channels  The channels it goes by, in their fixed order.
     * @param  ?BroadcastLongVersion  $longVersion  The subject and body an email carries; null until written.
     * @param  ?BroadcastShortVersion  $shortVersion  The body a text and a post carry; null until written.
     * @param  ?list<MailingListSummary>  $lists  The mailing lists it goes to, in the order they were chosen. Given by the read alone.
     * @param  ?list<BroadcastSharedPlace>  $sharedPlaces  The shared places a post goes to, each with where its post stands. Given by the read alone.
     * @param  ?\DateTimeInterface  $sendAt  When its send is to start, or started; null while no send is ordered.
     * @param  ?PersonSummary  $sendOrderedBy  Who ordered the send; null while none is, where the caller may not see their name, or where an integration key ordered it.
     * @param  ?PublicId  $sendOrderedByIntegrationKeyId  The integration key that ordered the send, where a key did; null while none is, or where a person did. Given only to a caller who may see integration keys.
     * @param  ?\DateTimeInterface  $startedAt  When the send started, and its recipients were worked out.
     * @param  ?\DateTimeInterface  $finishedAt  When the send finished.
     * @param  ?\DateTimeInterface  $canceledAt  When the send was canceled once it had started.
     * @param  list<BroadcastChannelResults>  $results  What came of the send, a row for each channel it goes by. Derived.
     * @param  ?list<BroadcastRecipientCount>  $recipientCounts  How many each channel it goes by would reach now, worked out when asked, as its preview counts them. Given by the read alone, while the broadcast is a draft or scheduled; null once its send started, when results carries the figures. Derived.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?PublicId  $announcementId  The announcement that holds it, which alone writes, sends and cancels it; null for a broadcast of its own.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public BroadcastStatus $status,
        public array $channels,
        public ?BroadcastLongVersion $longVersion,
        public ?BroadcastShortVersion $shortVersion,
        /** @var list<MailingListSummary>|null The mailing lists it goes to, in the order they were chosen. Given by the read alone. */
        #[ReadAlone] public ?array $lists,
        /** @var list<BroadcastSharedPlace>|null The shared places a post goes to, each with where its post stands. Given by the read alone. */
        #[ReadAlone] public ?array $sharedPlaces,
        public ?\DateTimeInterface $sendAt,
        public ?PersonSummary $sendOrderedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $sendOrderedByIntegrationKeyId,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $finishedAt,
        public ?\DateTimeInterface $canceledAt,
        #[Derived] public array $results,
        public \DateTimeInterface $createdAt,
        /** @var list<BroadcastRecipientCount>|null How many each channel it goes by would reach now, worked out when asked, as its preview counts them. Given by the read alone, while the broadcast is a draft or scheduled; null once its send started, when results carries the figures. */
        #[ReadAlone] #[Derived] public ?array $recipientCounts,
        public ?PublicId $announcementId = null,
    ) {}
}
