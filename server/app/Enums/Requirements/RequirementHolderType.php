<?php

declare(strict_types=1);

namespace App\Enums\Requirements;

/**
 * What holds a list of requirements, which a requirement a person is asked for comes from (docs/design.md CERT-15).
 */
enum RequirementHolderType: string
{
    /** A certification, whose requirements a person meets before it is granted to them. */
    case Certification = 'certification';
}
