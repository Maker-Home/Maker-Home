<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * The last time a published session was moved, and why (docs/design.md EVT-8). Why is given only where the
 * session is answered whole: the short answer of a session for members says when it moved and not why
 * (EVT-2).
 */
final readonly class SessionMove
{
    /**
     * @param  \DateTimeInterface  $movedAt  When it was moved.
     * @param  ?string  $reason  Why, as people read it; null in the short answer.
     */
    public function __construct(
        public \DateTimeInterface $movedAt,
        public ?string $reason,
    ) {}
}
