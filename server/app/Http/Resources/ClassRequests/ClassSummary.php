<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassRequests;

use App\Support\PublicId;

/**
 * Enough of a class to name it (docs/design.md EVT-1): its id, its title, which is its course's name, and
 * when its first meeting starts.
 */
final readonly class ClassSummary
{
    /**
     * @param  PublicId  $id  The class's id.
     * @param  string  $title  Its title.
     * @param  ?\DateTimeInterface  $startsAt  When its first meeting starts; null for a class with no meeting.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
        public ?\DateTimeInterface $startsAt,
    ) {}
}
