<?php

declare(strict_types=1);

namespace App\Http\Resources\SessionRequests;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Enough of a session to name it (EVT-1): its id, its title, which is its program's name, and
 * when it starts.
 */
#[Example(['id' => 'Bs5kD8tL', 'title' => 'CNC router basics', 'startsAt' => '2030-05-11T18:00:00Z'])]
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
