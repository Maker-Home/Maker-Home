<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCaseNote as Note;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A note an admin wrote on a case of a failed payment, as the API gives it (PAY-26): what
 * they wrote, whether it records a personal contact with the payer, when, and who wrote it. It is what
 * admins record about the payer for their own work.
 */
#[Example(['id' => 'Bs5kD8tL', 'words' => 'Called the payer; they will update the card this week.', 'contact' => true, 'writtenAt' => '2030-05-04T18:30:00Z'])]
final readonly class RecoveryCaseNote implements PersonRecordResource
{
    /**
     * @param  PublicId  $payerId  The case's payer, whom the note is about; not a field.
     * @param  PublicId  $id  The note's id.
     * @param  string  $words  What the admin wrote.
     * @param  bool  $contact  Whether it records a personal contact with the payer.
     * @param  \DateTimeInterface  $writtenAt  When it was written.
     * @param  ?Reference  $writtenBy  Who wrote it; null to a caller not signed in, and where an integration key wrote it.
     * @param  ?Reference  $writtenByIntegrationKey  The integration key that wrote it, where a key did; null where a person did.
     */
    public function __construct(
        private PublicId $payerId,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public string $words,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public bool $contact,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public \DateTimeInterface $writtenAt,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] #[References('person')] public ?Reference $writtenBy,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $writtenByIntegrationKey,
    ) {}

    /**
     * The answer for a note.
     *
     * @param  Note  $note  The note.
     * @param  PublicId  $payerId  The case's payer.
     * @param  ?Person  $writtenBy  Who wrote it; null to a caller not signed in, and where an integration key wrote it.
     * @param  ?Reference  $writtenByIntegrationKey  The integration key that wrote it, where a key did.
     */
    public static function of(Note $note, PublicId $payerId, ?Person $writtenBy, ?Reference $writtenByIntegrationKey): self
    {
        return new self($payerId, $note->publicId(), $note->words, $note->contact, $note->written_at, $writtenBy === null ? null : Reference::of($writtenBy), $writtenByIntegrationKey);
    }

    /**
     * The payer the note is about.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payerId;
    }
}
