<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Contract\References;
use App\Support\PublicId;
use App\Support\Queues\QueueItemNoteView;

/**
 * A note on a queue item, as the API gives it (docs/design.md QUE-2, SEC-10): who wrote it, where the
 * caller is given a mention of them (SEC-10), when, and what.
 */
final readonly class QueueItemNote
{
    /**
     * @param  PublicId  $id  The note's id.
     * @param  ?Reference  $by  Who wrote it; null to a caller not signed in.
     * @param  \DateTimeInterface  $at  When.
     * @param  string  $text  What they wrote.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public ?Reference $by,
        public \DateTimeInterface $at,
        public string $text,
    ) {}

    /**
     * The answer for a note.
     *
     * @param  QueueItemNoteView  $note  The note.
     * @param  \Closure(Person): bool  $mentionGiven  Whether the caller is given a mention of a person.
     */
    public static function of(QueueItemNoteView $note, \Closure $mentionGiven): self
    {
        return new self($note->id, $mentionGiven($note->by) ? Reference::of($note->by) : null, $note->at, $note->text);
    }
}
