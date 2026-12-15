<?php

declare(strict_types=1);

namespace App\Support\SessionChangeRequests;

use App\Enums\SessionChangeRequests\SessionChangeRequestType;
use App\Support\Sessions\SessionTimesInput;

/**
 * What an instructor asks of a class they teach, as sent (docs/design.md EVT-11): to cancel it, or to move
 * it, its start, its end and its areas as they would stand, and why; and, for a change made at once because nobody is
 * signed up for the class, whether a double booking is made.
 */
final readonly class SessionChangeRequestAsk
{
    /**
     * @param  SessionChangeRequestType  $type  Move or cancel.
     * @param  ?string  $reason  Why, as the admin reads it and, once made, as people read it on the calendar; null for none given.
     * @param  ?SessionTimesInput  $times  For a move, its start, its end where sent, and its areas; null for a cancel.
     * @param  bool  $allowDoubleBooking  Whether a move made at once to a time an area it names is held is made all the same.
     */
    public function __construct(
        public SessionChangeRequestType $type,
        public ?string $reason,
        public ?SessionTimesInput $times = null,
        public bool $allowDoubleBooking = false,
    ) {}
}
