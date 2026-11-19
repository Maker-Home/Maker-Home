<?php

declare(strict_types=1);

namespace App\Http\Resources\EventChangeRequests;

use App\Enums\Catalogue\Permission;
use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A request to move or cancel a class, as the API gives it (docs/design.md EVT-11): the class, who asked,
 * what is asked and why, where it stands, whether it was made at once with no admin deciding it, when it was
 * made, and, once decided, who decided it, when, and an admin's words where it was declined.
 */
final readonly class EventChangeRequest
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  EventChangeRequestEvent  $event  The class it is about.
     * @param  ?PersonSummary  $requestedBy  Who asked; left out to a caller who may not see their name.
     * @param  EventChangeRequestType  $type  Move or cancel.
     * @param  ?EventChangeRequestMove  $move  What a move asks; left out for a cancel.
     * @param  ?string  $reason  Why, as the instructor gave it; left out for a change made at once that gave none.
     * @param  EventChangeRequestState  $state  Waiting, or how it was decided.
     * @param  bool  $automatic  True for a move or a cancel made at once because nobody was signed up for the class: approved as it was made, and decided by no admin. False for every other request.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?PersonSummary  $decidedBy  Who approved, declined or withdrew it; left out while it waits, for one withdrawn because the class was moved or canceled, for one made at once, and to a caller who may not see their name.
     * @param  ?PublicId  $decidedByIntegrationKeyId  The integration key that approved or declined it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?\DateTimeInterface  $decidedAt  When it was decided; left out while it waits.
     * @param  ?string  $declineReason  An admin's words, for one declined; left out for any other.
     */
    public function __construct(
        public PublicId $id,
        public EventChangeRequestEvent $event,
        #[MayBeLeftOut] public ?PersonSummary $requestedBy,
        public EventChangeRequestType $type,
        #[MayBeLeftOut] public ?EventChangeRequestMove $move,
        #[MayBeLeftOut] public ?string $reason,
        public EventChangeRequestState $state,
        public bool $automatic,
        public \DateTimeInterface $createdAt,
        #[MayBeLeftOut] public ?PersonSummary $decidedBy = null,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $decidedByIntegrationKeyId = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $decidedAt = null,
        #[MayBeLeftOut] public ?string $declineReason = null,
    ) {}
}
