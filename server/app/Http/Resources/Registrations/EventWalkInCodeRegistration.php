<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Support\PublicId;

/**
 * The registration made with an event walk-in code (docs/design.md EVT-40): its id, and the person on the
 * roster by it.
 */
final readonly class EventWalkInCodeRegistration
{
    /**
     * @param  PublicId  $id  The registration's id.
     * @param  AttendeeSummary  $person  The person registered, as the roster names them.
     */
    public function __construct(
        public PublicId $id,
        public AttendeeSummary $person,
    ) {}
}
