<?php

declare(strict_types=1);

namespace App\Support\Registrations;

/**
 * The waiver signed in the call that registers (docs/design.md AGR-2, EVT-12): the version read, and the
 * name typed by whoever registers, who signs for themselves and, as guardian, for each child registered
 * with them who is not current in it.
 */
final readonly class WaiverSigning
{
    /**
     * @param  int  $versionNumber  The number of the waiver's version that was read, which must be the current one.
     * @param  string  $nameAsSigned  The name as typed.
     */
    public function __construct(
        public int $versionNumber,
        public string $nameAsSigned,
    ) {}
}
