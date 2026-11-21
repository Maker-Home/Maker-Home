<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\GivenRole;
use App\ApiClient\UnmetNeed;
use App\Support\Admin\MembershipWords;

/**
 * What the report of who has which role says of the certifications a holding's role needs
 * (docs/design.md PRM-7, CERT-8), each from the server's answer: for each one the holder lacks now, its
 * `unmetNeeds`, "Training out of date: {certification} stopped counting on {day}." (or that they do not
 * hold it, where the answer gives no day), words true of a lapse and of a revocation alike; and where a
 * needed one is due for renewal, its `stopsOn`, "Stops on {day} unless its training is renewed.", since
 * the holding names the day alone and not which certification is due.
 */
final class GivenRoleNeeds
{
    /**
     * The lines of the certifications the holder lacks now; empty where they lack none.
     *
     * @param  GivenRole  $holding  The holding, as the API answers it.
     * @return list<string>
     */
    public static function outOfDate(GivenRole $holding): array
    {
        return array_map(static fn (UnmetNeed $need): string => $need->since === null
            ? 'Training out of date: they do not hold '.$need->name.'.'
            : 'Training out of date: '.$need->name.' stopped counting on '.MembershipWords::day($need->since).'.', $holding->unmetNeeds);
    }

    /**
     * The line of the day the holding stops unless a certification due for renewal is renewed; null where
     * none is due.
     *
     * @param  GivenRole  $holding  The holding, as the API answers it.
     */
    public static function stops(GivenRole $holding): ?string
    {
        return $holding->stopsOn === null ? null : 'Stops on '.MembershipWords::day($holding->stopsOn).' unless its training is renewed.';
    }
}
