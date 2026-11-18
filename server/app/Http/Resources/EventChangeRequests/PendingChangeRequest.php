<?php

declare(strict_types=1);

namespace App\Http\Resources\EventChangeRequests;

use App\Enums\EventChangeRequests\EventChangeRequestType;
use App\Support\PublicId;

/**
 * The request to move or cancel a class that waits for an admin, as the class's answer names it to its
 * instructors and to an admin who runs events (docs/design.md EVT-11): its id and its type.
 */
final readonly class PendingChangeRequest
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  EventChangeRequestType  $type  Move or cancel.
     */
    public function __construct(
        public PublicId $id,
        public EventChangeRequestType $type,
    ) {}
}
