<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Queues\QueueItemNoteView;

/**
 * A note on a queue item, as the API gives it (docs/design.md QUE-2, SEC-10): who wrote it, where the
 * caller may see their name, when, and what.
 */
final readonly class QueueItemNote
{
    /**
     * @param  PublicId  $id  The note's id.
     * @param  ?PersonSummary  $by  Who wrote it; null where the caller may not see their name.
     * @param  \DateTimeInterface  $at  When.
     * @param  string  $text  What they wrote.
     */
    public function __construct(
        public PublicId $id,
        public ?PersonSummary $by,
        public \DateTimeInterface $at,
        public string $text,
    ) {}

    /**
     * The answer for a note.
     *
     * @param  QueueItemNoteView  $note  The note.
     * @param  \Closure(Person): bool  $nameShown  Whether the caller may see a person's name.
     */
    public static function of(QueueItemNoteView $note, \Closure $nameShown): self
    {
        return new self($note->id, $nameShown($note->by) ? PersonSummary::of($note->by) : null, $note->at, $note->text);
    }
}
