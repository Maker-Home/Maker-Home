<?php

declare(strict_types=1);

namespace App\Enums\Agreements;

/**
 * What a line of the type `agreement` in a person's activity says happened (docs/design.md ADM-2, AGR-3).
 */
enum AgreementActivity: string
{
    /** A version of an agreement was signed for the person, by them or by a parent or guardian. */
    case Signed = 'signed';
}
