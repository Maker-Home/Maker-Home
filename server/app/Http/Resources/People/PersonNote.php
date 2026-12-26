<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Models\People\PersonNote as PersonNoteRecord;
use App\Services\People\PersonNotes;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * An admin's note on a person, as the API gives it (ADM-2): free text that admins keep for their
 * own work, given only with the note's own permission and never to the person, whose own reads and tokens are
 * given none of it.
 */
#[Example(['personId' => 'Lt4wQ9zN', 'text' => 'Prefers to be called Sam. Helps run the electronics night.', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class PersonNote implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  Whose note it is.
     * @param  ?string  $text  The note, as typed; null where there is none.
     * @param  ?\DateTimeInterface  $updatedAt  When it was last changed; null where none was ever written.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Note)] #[AlwaysPresent] public ?string $text,
        #[Visibility(VisibilityClass::Note)] #[AlwaysPresent] public ?\DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a person's note.
     *
     * @param  Person  $person  Whose it is.
     * @param  ?PersonNoteRecord  $note  The note on record; null where there is none.
     */
    public static function of(Person $person, ?PersonNoteRecord $note): self
    {
        return new self($person->publicId(), $note?->text, $note?->updated_at);
    }

    /**
     * The answer for a person's note as it stands now, as its read gives it.
     *
     * @param  Person  $person  Whose it is.
     * @param  PersonNotes  $notes  The notes.
     */
    public static function read(Person $person, PersonNotes $notes): self
    {
        return self::of($person, $notes->of($person));
    }

    /**
     * The person whose note it is.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
