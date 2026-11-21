<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\GivenRole;
use App\ApiClient\GivenRoleLimit;
use App\ApiClient\HoldingLimitType;

/**
 * What a list of holdings says of a holding's limit (docs/design.md PRM-5), the one place of these words:
 * "Limited to the area {name}", "Limited to the course {name}" or "Limited to the mailing list {name}",
 * named from the records the page read ({@see LimitChoices}); where the record is not among them, "Limited
 * to one area", "one course" or "one mailing list". A holding with no limit has no line.
 */
final class HoldingLimitWords
{
    /**
     * The line under the holding's role; null for a holding with no limit.
     *
     * @param  GivenRole  $holding  The holding, as the API answers it.
     * @param  LimitChoices  $read  The records the page read.
     */
    public static function line(GivenRole $holding, LimitChoices $read): ?string
    {
        if ($holding->limit === null) {
            return null;
        }
        $name = $read->nameOf($holding->limit);

        return 'Limited to '.($name === null ? self::one($holding->limit) : 'the '.self::type($holding->limit).' '.$name);
    }

    /**
     * The words of a limit whose record is not among those read: "one area", "one course", "one mailing list".
     *
     * @param  GivenRoleLimit  $limit  The limit.
     */
    public static function one(GivenRoleLimit $limit): string
    {
        return 'one '.self::type($limit);
    }

    /**
     * The type of record a limit names, as a person reads it.
     *
     * @param  GivenRoleLimit  $limit  The limit.
     */
    private static function type(GivenRoleLimit $limit): string
    {
        return match ($limit->type) {
            HoldingLimitType::Area => 'area',
            HoldingLimitType::Course => 'course',
            HoldingLimitType::MailingList => 'mailing list',
            default => 'record',
        };
    }
}
