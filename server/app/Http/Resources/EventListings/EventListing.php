<?php

declare(strict_types=1);

namespace App\Http\Resources\EventListings;

use App\Enums\Catalogue\Permission;
use App\Enums\EventListings\EventListingDue;
use App\Enums\EventListings\EventListingStatus;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A listing of an event at a place it is posted to, as the API gives it (docs/design.md EVT-13, EVT-38):
 * the place, where it stands and what is due, both worked out now, its address there, when it was last
 * posted and who marked it posted by hand, and the words of the last failure.
 */
final readonly class EventListing
{
    /**
     * @param  EventPublisher  $publisher  The place.
     * @param  EventListingStatus  $status  Where it stands, worked out now.
     * @param  ?EventListingDue  $due  What is due there now; null for nothing.
     * @param  ?string  $address  Its address at the place; null where none is known.
     * @param  ?\DateTimeInterface  $postedAt  When it was last posted, changed or canceled there; null until it is.
     * @param  ?PersonSummary  $postedBy  Who marked it posted by hand; left out where the system posted it, where a key marked it, and to a caller who may not see their name.
     * @param  ?PublicId  $postedByIntegrationKeyId  The integration key that marked it posted, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?string  $failure  The words of the last failure, or of why the place takes it only by hand; null when the last call went through.
     */
    public function __construct(
        public EventPublisher $publisher,
        public EventListingStatus $status,
        public ?EventListingDue $due,
        public ?string $address,
        public ?\DateTimeInterface $postedAt,
        #[MayBeLeftOut] public ?PersonSummary $postedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $postedByIntegrationKeyId,
        public ?string $failure,
    ) {}
}
