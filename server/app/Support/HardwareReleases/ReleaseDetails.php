<?php

declare(strict_types=1);

namespace App\Support\HardwareReleases;

/**
 * What a type of hardware that takes releases says of them (docs/design.md HW-15): the first line of its
 * statements, which names what a statement is about so that one for another type is never read as its
 * own, and the label of the PEM block its public key is installed as. Each is the hardware's own, written
 * as the hardware writes it.
 */
final readonly class ReleaseDetails
{
    /**
     * @param  string  $statementFirstLine  The first line of each statement, such as `makerhome-reader release`.
     * @param  string  $publicKeyLabel  The PEM block's label, such as `MAKERHOME READER RELEASE PUBLIC KEY`.
     */
    public function __construct(
        public string $statementFirstLine,
        public string $publicKeyLabel,
    ) {}
}
