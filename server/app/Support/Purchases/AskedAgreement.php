<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Models\Agreements\AgreementVersion;

/**
 * An agreement a purchase asks (docs/design.md AGR-2, EVT-12): the version current now, for which attendee,
 * and whether it must be signed before the purchase is paid or completed.
 */
final readonly class AskedAgreement
{
    /**
     * @param  AgreementVersion  $version  The version current now.
     * @param  int  $attendee  For whom: 0 for the buyer, then each other person in the type's order.
     * @param  bool  $required  Whether paying or completing waits for it.
     */
    public function __construct(
        public AgreementVersion $version,
        public int $attendee,
        public bool $required,
    ) {}
}
