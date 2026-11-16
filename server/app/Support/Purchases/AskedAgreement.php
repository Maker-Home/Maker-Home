<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Models\Agreements\AgreementVersion;

/**
 * An agreement a purchase asks (docs/design.md AGR-2, EVT-12): the version current now, for which attendee,
 * whether it must be signed before the purchase is paid or completed, and whether a parent or guardian
 * signs it, so the purchase takes no signature for it.
 */
final readonly class AskedAgreement
{
    /**
     * @param  AgreementVersion  $version  The version current now.
     * @param  int  $attendee  For whom: 0 for the buyer, then each other person in the type's order.
     * @param  bool  $required  Whether paying or completing waits for it.
     * @param  bool  $guardianSigns  Whether the attendee is under 18 and the buyer is not their guardian, so
     *                               a guardian on record signs it and the purchase takes no signature for it.
     */
    public function __construct(
        public AgreementVersion $version,
        public int $attendee,
        public bool $required,
        public bool $guardianSigns = false,
    ) {}
}
