<?php

declare(strict_types=1);

namespace App\Http\Resources\Closures;

use App\Enums\Catalogue\Permission;
use App\Enums\Closures\ClosureState;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\Derived;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A closure, as the API gives it (docs/design.md EVT-27): its period, why, the announcement posted with it,
 * where it stands, who declared it and when, and, once lifted, who lifted it, when and the reopening
 * announcement posted then. Each announcement is read with readAnnouncement. It names no events: the
 * events of its period are read with the list of events over a span.
 */
final readonly class Closure
{
    /**
     * @param  PublicId  $id  The closure's id.
     * @param  \DateTimeInterface  $startsAt  When it starts.
     * @param  \DateTimeInterface  $endsAt  When it ends.
     * @param  string  $reason  Why.
     * @param  PublicId  $announcementId  The announcement posted with it (readAnnouncement).
     * @param  ClosureState  $state  Where it stands, worked out now.
     * @param  ?PersonSummary  $declaredBy  Who declared it; left out to a caller who may not see their name, and where a key declared it.
     * @param  ?PublicId  $declaredByIntegrationKeyId  The integration key that declared it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  \DateTimeInterface  $createdAt  When it was declared.
     * @param  ?\DateTimeInterface  $liftedAt  When it was lifted; left out while it is not.
     * @param  ?PersonSummary  $liftedBy  Who lifted it; left out while it is not lifted, and to a caller who may not see their name.
     * @param  ?PublicId  $liftedByIntegrationKeyId  The integration key that lifted it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?PublicId  $reopeningAnnouncementId  The reopening announcement, posted when it was lifted; left out while it is not lifted.
     */
    public function __construct(
        public PublicId $id,
        public \DateTimeInterface $startsAt,
        public \DateTimeInterface $endsAt,
        public string $reason,
        public PublicId $announcementId,
        #[Derived] public ClosureState $state,
        #[MayBeLeftOut] public ?PersonSummary $declaredBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $declaredByIntegrationKeyId,
        public \DateTimeInterface $createdAt,
        #[MayBeLeftOut] public ?\DateTimeInterface $liftedAt = null,
        #[MayBeLeftOut] public ?PersonSummary $liftedBy = null,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $liftedByIntegrationKeyId = null,
        #[MayBeLeftOut] public ?PublicId $reopeningAnnouncementId = null,
    ) {}
}
