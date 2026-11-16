<?php

declare(strict_types=1);

namespace App\Support\Agreements;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\AgreementVersion;
use App\Models\People\Person;

/**
 * A signature to record (docs/design.md AGR-2, AGR-5, AGR-8): the version, whom it is for, the guardian
 * who signs for a child where one does, where, the name as signed, and, for one signed before it is
 * recorded, the moment it was signed. Otherwise it is signed at the moment it is recorded.
 */
final readonly class SignatureToRecord
{
    /**
     * @param  AgreementVersion  $version  The version signed, which must be the current one at the moment it is signed.
     * @param  Person  $person  Whom it is for.
     * @param  string  $nameAsSigned  The name as typed by whoever signed.
     * @param  AgreementSigningPlace  $place  Where it is signed.
     * @param  ?Person  $guardian  The guardian on record who signs for a person under 18; null where the
     *                             person signs for themselves.
     * @param  ?\DateTimeImmutable  $signedAt  The moment it was signed, where that was before it is recorded,
     *                                         as for one kept with a purchase; null for one signed now.
     */
    public function __construct(
        public AgreementVersion $version,
        public Person $person,
        public string $nameAsSigned,
        public AgreementSigningPlace $place,
        public ?Person $guardian = null,
        public ?\DateTimeImmutable $signedAt = null,
    ) {}
}
