<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Purchases\PurchaseAgreementState;

/**
 * An agreement a purchase asks, as the API gives it (AGR-2): the version to read and sign,
 * for whom, whether paying waits for it, whether a parent or guardian signs it, and whether it is signed.
 */
#[Example(['documentId' => 'Jx4pS9mC', 'versionNumber' => 1, 'title' => 'Shop safety agreement', 'attendee' => 0, 'required' => true, 'signed' => false, 'guardianSigns' => false])]
final readonly class PurchaseAgreement
{
    /**
     * @param  PublicId  $documentId  The document that must be signed, the agreement, whose version readDocumentVersion reads.
     * @param  int  $versionNumber  The version to read and sign.
     * @param  string  $title  The title of the version to read and sign.
     * @param  int  $attendee  For whom: 0 for the buyer, then each other person in the order they were given.
     * @param  bool  $required  Whether the purchase is paid or completed only once it is signed.
     * @param  bool  $signed  Whether it is signed: with the purchase, or on the record of a buyer on record.
     * @param  bool  $guardianSigns  Whether the attendee is under 18 and the buyer is not their guardian, so a
     *                               parent or guardian on record signs it and the purchase takes no signature for it.
     */
    public function __construct(
        public PublicId $documentId,
        public int $versionNumber,
        public string $title,
        public int $attendee,
        public bool $required,
        public bool $signed,
        public bool $guardianSigns,
    ) {}

    /**
     * The answer for an agreement's state.
     *
     * @param  PurchaseAgreementState  $state  The state.
     *
     * @throws \LogicException When the document's id is not a public id, which no stored id is not.
     */
    public static function of(PurchaseAgreementState $state): self
    {
        $documentId = PublicId::fromText($state->documentId);
        if (! $documentId instanceof PublicId) {
            throw new \LogicException('A stored id is a public id.');
        }

        return new self($documentId, $state->versionNumber, $state->title, $state->attendee, $state->required, $state->signed, $state->guardianSigns);
    }
}
