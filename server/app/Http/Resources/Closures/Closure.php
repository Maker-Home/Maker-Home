<?php

declare(strict_types=1);

namespace App\Http\Resources\Closures;

use App\Enums\Closures\ClosureState;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A closure, as the API gives it (EVT-27): its period, why, the announcement posted with it,
 * where it stands, who declared it and when, and, once lifted, who lifted it, when and the reopening
 * announcement posted then. Each announcement is read with readAnnouncement. It names no sessions: the
 * sessions of its period are read with the list of sessions over a span.
 */
#[Example(['id' => 'Bs5kD8tL', 'startsAt' => '2030-07-04T04:00:00Z', 'endsAt' => '2030-07-05T04:00:00Z', 'reason' => 'Closed for the holiday.', 'announcementId' => 'Qe6tH2vZ', 'state' => 'declared', 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class Closure
{
    /**
     * @param  PublicId  $id  The closure's id.
     * @param  \DateTimeInterface  $startsAt  When it starts.
     * @param  \DateTimeInterface  $endsAt  When it ends.
     * @param  string  $reason  Why.
     * @param  PublicId  $announcementId  The announcement posted with it (readAnnouncement).
     * @param  ClosureState  $state  Where it stands, worked out now.
     * @param  ?Reference  $declaredBy  Who declared it; left out to a caller not signed in, and where a key declared it.
     * @param  ?Reference  $declaredByIntegrationKey  The integration key that declared it, where a key did; null otherwise.
     * @param  \DateTimeInterface  $createdAt  When it was declared.
     * @param  ?\DateTimeInterface  $liftedAt  When it was lifted; left out while it is not.
     * @param  ?Reference  $liftedBy  Who lifted it; left out while it is not lifted, and to a caller not signed in.
     * @param  ?Reference  $liftedByIntegrationKey  The integration key that lifted it, where a key did; null otherwise.
     * @param  ?PublicId  $reopeningAnnouncementId  The reopening announcement, posted when it was lifted; left out while it is not lifted.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public string $reason,
        public PublicId $announcementId,
        #[Derived] public ClosureState $state,
        #[MayBeLeftOut] #[References('person')] public ?Reference $declaredBy,
        #[References('integrationKey')] public ?Reference $declaredByIntegrationKey,
        public \DateTimeInterface $createdAt,
        #[MayBeLeftOut] public ?\DateTimeInterface $liftedAt = null,
        #[MayBeLeftOut] #[References('person')] public ?Reference $liftedBy = null,
        #[References('integrationKey')] public ?Reference $liftedByIntegrationKey = null,
        #[MayBeLeftOut] public ?PublicId $reopeningAnnouncementId = null,
    ) {}
}
