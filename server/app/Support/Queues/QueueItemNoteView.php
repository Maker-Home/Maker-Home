<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Models\People\Person;
use App\Support\PublicId;

/**
 * One note on a queue item, with the person who wrote it (docs/design.md QUE-2).
 */
final readonly class QueueItemNoteView
{
    /**
     * @param  PublicId  $id  The note's id.
     * @param  Person  $by  Who wrote it.
     * @param  \DateTimeImmutable  $at  When.
     * @param  string  $text  What they wrote.
     */
    public function __construct(
        public PublicId $id,
        public Person $by,
        public \DateTimeImmutable $at,
        public string $text,
    ) {}
}
