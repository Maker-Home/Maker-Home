<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

use App\Support\Contract\Example;

/**
 * The last time a published session was moved, and why (EVT-8).
 */
#[Example(['movedAt' => '2030-05-04T18:30:00Z', 'reason' => 'The shop is closed that day for a repair.'])]
final readonly class SessionMove
{
    /**
     * @param  \DateTimeInterface  $movedAt  When it was moved.
     * @param  string  $reason  Why, as people read it.
     */
    public function __construct(
        public \DateTimeInterface $movedAt,
        public string $reason,
    ) {}
}
