<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionListings;

use App\Enums\SessionListings\SessionListingDue;
use App\Enums\SessionListings\SessionListingState;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;

/**
 * A listing of a session at a place it is posted to, as the API gives it (EVT-13, EVT-38):
 * the place, whether the session is posted there, where it stands and what is due, both worked out now, its
 * URL there, when it was last posted and who marked it posted by hand, the words of the last failure,
 * and what to post by hand while it waits for a person.
 */
#[Example(['posted' => true, 'state' => 'posted', 'due' => null, 'url' => 'https://events.example.org/e/8812', 'postedAt' => '2030-04-20T15:05:00Z', 'failure' => null])]
final readonly class SessionListing
{
    /**
     * @param  Reference  $publisher  The place.
     * @param  bool  $posted  Whether the session is posted there: what whoever manages it chose, else the place's default for its type, else true. Fixed for each place when the session is published.
     * @param  SessionListingState  $state  Where it stands, worked out now.
     * @param  ?SessionListingDue  $due  What is due there now; null for nothing.
     * @param  ?string  $url  Its URL at the place; null where none is known.
     * @param  ?\DateTimeInterface  $postedAt  When it was last posted, changed or canceled there; null until it is.
     * @param  ?Reference  $postedBy  Who marked it posted by hand; left out where the system posted it, where a key marked it, and to a caller not signed in.
     * @param  ?Reference  $postedByIntegrationKey  The integration key that marked it posted, where a key did; null otherwise.
     * @param  ?string  $failure  The words of the last failure, or of why the place takes it only by hand; null when the last call went through.
     * @param  ?PreparedSessionListing  $prepared  What to post at the place by hand, while it waits for a person; null otherwise.
     */
    public function __construct(
        #[References('sessionPublisher')] public Reference $publisher,
        public bool $posted,
        public SessionListingState $state,
        public ?SessionListingDue $due,
        public ?string $url,
        public ?\DateTimeInterface $postedAt,
        #[MayBeLeftOut] #[References('person')] public ?Reference $postedBy,
        #[References('integrationKey')] public ?Reference $postedByIntegrationKey,
        public ?string $failure,
        public ?PreparedSessionListing $prepared,
    ) {}
}
