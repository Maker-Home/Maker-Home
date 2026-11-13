<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Http\Resources\Roles\PersonSummary;
use App\Support\PublicId;
use App\Support\Queues\QueueItemNoteView;

/**
 * A note on a queue item, as the API gives it (docs/design.md QUE-2): who wrote it, when, and what.
 */
final readonly class QueueItemNote
{
    /**
     * @param  PublicId  $id  The note's id.
     * @param  PersonSummary  $by  Who wrote it.
     * @param  \DateTimeInterface  $at  When.
     * @param  string  $text  What they wrote.
     */
    public function __construct(
        public PublicId $id,
        public PersonSummary $by,
        public \DateTimeInterface $at,
        public string $text,
    ) {}

    /**
     * The answer for a note.
     *
     * @param  QueueItemNoteView  $note  The note.
     */
    public static function of(QueueItemNoteView $note): self
    {
        return new self($note->id, PersonSummary::of($note->by), $note->at, $note->text);
    }
}
