<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * An earlier class of the same course that a person on a roster came to and was marked Did not complete in,
 * with the note left for whoever teaches them next (docs/design.md EVT-10).
 */
final readonly class NotCompletedBefore
{
    /**
     * @param  Reference  $event  The earlier class.
     * @param  ?\DateTimeInterface  $endsAt  When its last meeting ended; null for a class with no meeting.
     * @param  string  $note  Why they did not complete it, and what was left to do, in the instructor's words.
     */
    public function __construct(
        #[References('event')] public Reference $event,
        public ?\DateTimeInterface $endsAt,
        public string $note,
    ) {}
}
