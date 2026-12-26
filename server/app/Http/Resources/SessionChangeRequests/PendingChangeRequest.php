<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionChangeRequests;

use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The request to move or cancel a session that waits for an admin, as the session's answer names it to its
 * instructors and to an admin who runs events (EVT-11): its id and its type.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'move'])]
final readonly class PendingChangeRequest
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  SessionChangeRequestType  $type  Move or cancel.
     */
    public function __construct(
        public PublicId $id,
        public SessionChangeRequestType $type,
    ) {}
}
