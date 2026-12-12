<?php

declare(strict_types=1);

namespace App\Support\Agreements;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;

/**
 * A signature to record (docs/design.md AGR-2, AGR-5, AGR-8): the version, whom it is for, the guardian
 * who signs for a child where one does, where, the name as signed, and, for one signed before it is
 * recorded, the moment it was signed, and the signature request it is given through, where it is.
 * Otherwise it is signed at the moment it is recorded. One signed at a check-in tablet also carries the
 * type of credential shown and who had pointed the tablet, each copied once from records the server holds.
 */
final readonly class RecordSignatureRequest
{
    /**
     * @param  DocumentVersion  $version  The version signed, which must be the current one at the moment it is signed.
     * @param  Person  $person  Whom it is for.
     * @param  string  $nameAsSigned  The name as typed by whoever signed.
     * @param  AgreementSigningPlace  $place  Where it is signed.
     * @param  ?Person  $guardian  The guardian on record who signs for a person under 18; null where the
     *                             person signs for themselves.
     * @param  ?\DateTimeImmutable  $signedAt  The moment it was signed, where that was before it is recorded,
     *                                         as for one kept with a purchase; null for one signed now.
     * @param  ?int  $signatureRequestKey  The row key of the signature request it is given through, at a
     *                                     class's check-in (AGR-6); null for one given any other way.
     * @param  bool  $guardianNotOnRecord  Whether a parent or guardian not on record signs for a person under
     *                                     18 in the name typed, which only a signature request at the
     *                                     door takes (AGR-6, AGR-8); false for every other.
     * @param  ?AccessCredentialType  $credentialType  At a check-in tablet, the type of credential the
     *                                                 person's check-in was made by, its code never; null
     *                                                 where none was shown, and at every other place.
     * @param  ?int  $pointedByPersonKey  At a check-in tablet, the row key of the person who had pointed it
     *                                    at the class at the moment of signing; null where nobody on record
     *                                    had, and at every other place.
     */
    public function __construct(
        public DocumentVersion $version,
        public Person $person,
        public string $nameAsSigned,
        public AgreementSigningPlace $place,
        public ?Person $guardian = null,
        public ?\DateTimeImmutable $signedAt = null,
        public ?int $signatureRequestKey = null,
        public bool $guardianNotOnRecord = false,
        public ?AccessCredentialType $credentialType = null,
        public ?int $pointedByPersonKey = null,
    ) {}
}
