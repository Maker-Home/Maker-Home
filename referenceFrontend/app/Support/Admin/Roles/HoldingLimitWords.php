<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\HoldingLimitType;
use App\ApiClient\RoleGrant;
use App\ApiClient\RoleGrantLimit;

/**
 * What a list of holdings says of a holding's limit (docs/design.md PRM-5), the one place of these words:
 * "Limited to the area {name}", "Limited to the program {name}" or "Limited to the mailing list {name}",
 * named from the records the page read ({@see LimitChoices}); where the record is not among them, "Limited
 * to one area", "one program" or "one mailing list". A holding with no limit has no line.
 */
final class HoldingLimitWords
{
    /**
     * The line under the holding's role; null for a holding with no limit.
     *
     * @param  RoleGrant  $grant  The holding, as the API answers it.
     * @param  LimitChoices  $read  The records the page read.
     */
    public static function line(RoleGrant $grant, LimitChoices $read): ?string
    {
        if ($grant->limit === null) {
            return null;
        }
        $name = $read->nameOf($grant->limit);

        return 'Limited to '.($name === null ? self::one($grant->limit) : 'the '.self::type($grant->limit).' '.$name);
    }

    /**
     * The words of a limit whose record is not among those read: "one area", "one program", "one mailing list".
     *
     * @param  RoleGrantLimit  $limit  The limit.
     */
    public static function one(RoleGrantLimit $limit): string
    {
        return 'one '.self::type($limit);
    }

    /**
     * The type of record a limit names, as a person reads it.
     *
     * @param  RoleGrantLimit  $limit  The limit.
     */
    private static function type(RoleGrantLimit $limit): string
    {
        return match ($limit->type) {
            HoldingLimitType::Area => 'area',
            HoldingLimitType::Program => 'program',
            HoldingLimitType::MailingList => 'mailing list',
            default => 'record',
        };
    }
}
