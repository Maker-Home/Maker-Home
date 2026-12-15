<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * A session's canceling, and why (docs/design.md EVT-8). A published session that is canceled stays on the
 * calendar, marked so, until it is over.
 */
final readonly class SessionCancellation
{
    /**
     * @param  \DateTimeInterface  $canceledAt  When it was canceled.
     * @param  string  $reason  Why, as people read it.
     */
    public function __construct(
        public \DateTimeInterface $canceledAt,
        public string $reason,
    ) {}
}
