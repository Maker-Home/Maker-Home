<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionRequests;

use App\Support\PublicId;

/**
 * Enough of a session to name it (docs/design.md EVT-1): its id, its title, which is its program's name, and
 * when it starts.
 */
final readonly class SessionSummary
{
    /**
     * @param  PublicId  $id  The session's id.
     * @param  string  $title  Its title.
     * @param  \DateTimeInterface  $startsAt  When it starts.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public \DateTimeInterface $startsAt,
    ) {}
}
