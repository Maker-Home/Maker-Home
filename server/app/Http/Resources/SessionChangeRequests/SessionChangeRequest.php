<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionChangeRequests;

use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A request to move or cancel a session, as the API gives it (EVT-11): the session, who asked,
 * what is asked and why, where it stands, whether it was made at once with no admin deciding it, when it was
 * made, and, once decided, who decided it, when, and an admin's words for one declined.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'move', 'reason' => 'I am away that weekend.', 'state' => 'pending', 'automatic' => false, 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class SessionChangeRequest
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  Reference  $session  The session it is about, by its title, its program's.
     * @param  ?Reference  $requestedBy  Who asked; left out to a caller not signed in.
     * @param  SessionChangeRequestType  $type  Move or cancel.
     * @param  ?SessionChangeRequestMove  $move  What a move asks; left out for a cancel.
     * @param  ?string  $reason  Why, as the instructor gave it; left out for a change made at once that gave none.
     * @param  SessionChangeRequestState  $state  Waiting, or how it was decided.
     * @param  bool  $automatic  True for a move or a cancel made at once because nobody was signed up for the session: approved as it was made, and decided by no admin. False for every other request.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?Reference  $decidedBy  Who approved, declined or withdrew it; left out while it waits, for one withdrawn because the session was moved or canceled, for one made at once, and to a caller not signed in.
     * @param  ?Reference  $decidedByIntegrationKey  The integration key that approved or declined it, where a key did; null otherwise.
     * @param  ?\DateTimeInterface  $decidedAt  When it was decided; left out while it waits.
     * @param  ?string  $declineReason  An admin's words, for one declined; left out for any other.
     */
    public function __construct(
        public PublicId $id,
        #[References('session')] public Reference $session,
        #[MayBeLeftOut] #[References('person')] public ?Reference $requestedBy,
        public SessionChangeRequestType $type,
        #[MayBeLeftOut] public ?SessionChangeRequestMove $move,
        #[MayBeLeftOut] public ?string $reason,
        public SessionChangeRequestState $state,
        public bool $automatic,
        public \DateTimeInterface $createdAt,
        #[MayBeLeftOut] #[References('person')] public ?Reference $decidedBy = null,
        #[References('integrationKey')] public ?Reference $decidedByIntegrationKey = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $decidedAt = null,
        #[MayBeLeftOut] public ?string $declineReason = null,
    ) {}
}
