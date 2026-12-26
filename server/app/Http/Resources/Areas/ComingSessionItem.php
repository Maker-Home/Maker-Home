<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A coming session held in an area that retiring it would move, as the preview names it
 * (ACC-29, EVT-25): its id, its title and when it starts, given only where the
 * caller may read the session.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'CNC router basics', 'startsAt' => '2030-05-11T18:00:00Z'])]
final readonly class ComingSessionItem
{
    /**
     * @param  PublicId  $id  The session's id.
     * @param  string  $name  Its title.
     * @param  \DateTimeImmutable  $startsAt  When it starts.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public \DateTimeImmutable $startsAt,
    ) {}
}
