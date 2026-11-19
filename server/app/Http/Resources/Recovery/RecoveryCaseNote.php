<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCaseNote as Note;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A note an admin wrote on a case of a failed payment, as the API gives it (docs/design.md PAY-26): what
 * they wrote, whether it records a personal contact with the payer, when, and who wrote it. It is what
 * admins record about the payer for their own work.
 */
final readonly class RecoveryCaseNote implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $payerId  The case's payer, whom the note is about; not a field.
     * @param  PublicId  $id  The note's id.
     * @param  string  $words  What the admin wrote.
     * @param  bool  $contact  Whether it records a personal contact with the payer.
     * @param  \DateTimeInterface  $writtenAt  When it was written.
     * @param  ?PersonSummary  $writtenBy  Who wrote it; null where the caller may not see their name, and where an integration key wrote it.
     * @param  ?PublicId  $writtenByIntegrationKeyId  The integration key that wrote it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     */
    public function __construct(
        private PublicId $payerId,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public string $words,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public bool $contact,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public \DateTimeInterface $writtenAt,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public ?PersonSummary $writtenBy,
        #[Visibility(VisibilityClass::Admin)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $writtenByIntegrationKeyId,
    ) {}

    /**
     * The answer for a note.
     *
     * @param  Note  $note  The note.
     * @param  PublicId  $payerId  The case's payer.
     * @param  ?Person  $writtenBy  Who wrote it; null where the caller may not see their name, and where an integration key wrote it.
     * @param  ?PublicId  $writtenByIntegrationKeyId  The integration key that wrote it, where a key did.
     */
    public static function of(Note $note, PublicId $payerId, ?Person $writtenBy, ?PublicId $writtenByIntegrationKeyId): self
    {
        return new self($payerId, $note->publicId(), $note->words, $note->contact, $note->written_at, $writtenBy === null ? null : PersonSummary::of($writtenBy), $writtenByIntegrationKeyId);
    }

    /**
     * The payer the note is about.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->payerId;
    }
}
