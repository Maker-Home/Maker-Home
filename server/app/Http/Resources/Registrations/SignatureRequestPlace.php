<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Support\Contract\Derived;

/**
 * Where a signature request was made at a check-in tablet from a badge or a session pass scanned there,
 * pointed at a session or not (docs/design.md HW-12, ACC-30, AGR-8): what the tablet's place still asks the
 * person to sign now, so the tablet can open the next agreement or say that nothing is left.
 */
final readonly class SignatureRequestPlace
{
    /**
     * @param  list<CheckInToSign>  $toSign  Each agreement the tablet's place requires that the person is not current in now, in the place's order, with who still signs it; empty once nothing is left, and where the tablet is gone.
     */
    public function __construct(
        #[Derived] public array $toSign,
    ) {}
}
