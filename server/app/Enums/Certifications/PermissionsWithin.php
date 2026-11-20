<?php

declare(strict_types=1);

namespace App\Enums\Certifications;

use App\Enums\Catalogue\HoldingLimitType;

/**
 * Where the permissions a certification carries reach (docs/design.md PRM-5), where they do not reach
 * everywhere: the area it is managed from, or each course whose instructor certification it is (CERT-11).
 * The records are worked out when asked and never stored apart (P6).
 */
enum PermissionsWithin: string
{
    /** The area it is managed from, with every area inside it. */
    case Area = 'area';

    /** Each course in use whose instructor certification it is: what that course grants or refreshes. */
    case Course = 'course';

    /**
     * The type of record the limit is to.
     */
    public function limitType(): HoldingLimitType
    {
        return match ($this) {
            self::Area => HoldingLimitType::Area,
            self::Course => HoldingLimitType::Course,
        };
    }
}
