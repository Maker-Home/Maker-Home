<?php

declare(strict_types=1);

namespace App\Enums\Permissions;

use App\Enums\Catalogue\HoldingLimitType;
use App\Support\Permissions\GrantLimit;

/**
 * Where a certification gives a permission (docs/design.md PRM-5, PRM-8): everywhere, within the area it
 * belongs to, or within the program whose instructor certification it is. The records it is given on
 * are the answer's limits, as for a role held with a limit.
 */
enum GrantedWithin: string
{
    /** Every record. */
    case Everywhere = 'everywhere';

    /** The area it belongs to, with every area inside it. */
    case Area = 'area';

    /** The program whose instructor certification it is. */
    case Program = 'program';

    /**
     * Where a permission given under a limit, or under none, is given.
     *
     * @param  ?GrantLimit  $limit  The limit; null for everywhere.
     *
     * @throws \LogicException When the limit is of a type a certification never reaches.
     */
    public static function of(?GrantLimit $limit): self
    {
        return match ($limit?->type) {
            null => self::Everywhere,
            HoldingLimitType::Area => self::Area,
            HoldingLimitType::Program => self::Program,
            HoldingLimitType::MailingList => throw new \LogicException('A certification never gives a permission within a mailing list.'),
        };
    }
}
