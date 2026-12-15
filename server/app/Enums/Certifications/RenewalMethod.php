<?php

declare(strict_types=1);

namespace App\Enums\Certifications;

/**
 * A way a certification may be renewed, giving it another validity period without earning it again
 * (docs/design.md CERT-7, D53).
 */
enum RenewalMethod: string
{
    /** By completing its refresher program, usually shorter than the program that grants it. */
    case RefresherProgram = 'refresherProgram';

    /** By completing the program that grants it again. */
    case Program = 'program';

    /** By a new grant from a person allowed to grant it by hand. */
    case Grant = 'grant';
}
