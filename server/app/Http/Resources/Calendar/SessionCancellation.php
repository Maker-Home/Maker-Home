<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Support\Contract\Example;

/**
 * A session's canceling, and why (EVT-8). A published session that is canceled stays on the
 * calendar, marked so, until it is over.
 */
#[Example(['canceledAt' => '2030-05-04T18:30:00Z', 'reason' => 'The instructor is ill; a new date follows.'])]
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
