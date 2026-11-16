<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

use App\Support\Purchases\PurchaseAgreementState;

/**
 * An agreement a purchase asks, as the API gives it (docs/design.md AGR-2): the version to read and sign,
 * for whom, whether paying waits for it, whether a parent or guardian signs it, and whether it is signed.
 */
final readonly class PurchaseAgreement
{
    /**
     * @param  string  $agreementKey  The agreement's key, which readAgreementVersion reads it by.
     * @param  int  $versionNumber  The version to read and sign.
     * @param  string  $name  The agreement's name.
     * @param  int  $attendee  For whom: 0 for the buyer, then each other person in the order they were given.
     * @param  bool  $required  Whether the purchase is paid or completed only once it is signed.
     * @param  bool  $signed  Whether it is signed: with the purchase, or on the record of a buyer on record.
     * @param  bool  $guardianSigns  Whether the attendee is under 18 and the buyer is not their guardian, so a
     *                               parent or guardian on record signs it and the purchase takes no signature for it.
     */
    public function __construct(
        public string $agreementKey,
        public int $versionNumber,
        public string $name,
        public int $attendee,
        public bool $required,
        public bool $signed,
        public bool $guardianSigns,
    ) {}

    /**
     * The answer for an agreement's state.
     *
     * @param  PurchaseAgreementState  $state  The state.
     */
    public static function of(PurchaseAgreementState $state): self
    {
        return new self($state->agreementKey, $state->versionNumber, $state->name, $state->attendee, $state->required, $state->signed, $state->guardianSigns);
    }
}
