<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\GivenRole;
use App\ApiClient\NeededCertification;
use App\ApiClient\UnmetNeed;
use App\ApiClient\UnmetNeedReason;
use App\Support\Admin\MembershipWords;

/**
 * What the report of who has which role says of the certifications a holding's role needs
 * (docs/design.md PRM-7, CERT-8), each from the server's answer: for each one the holder lacks now, its
 * `unmetNeeds`, a line by the need's `reason`: "Training out of date: {certification} ran out on {day}."
 * where it expired or lapsed, "… was revoked on {day}." where it was revoked, "… they do not hold
 * {certification}." where they never held it, "… {certification} was deleted." where it was deleted, and
 * for a reason this frontend does not know, "… {certification} stopped counting on {day}." or, where the
 * answer gives no day, that they do not hold it; and where a needed one is due for renewal, its `stopsOn`,
 * "Stops on {day} unless {certification} is renewed." naming those due that day
 * (`stopsOnCertifications`), or "… unless its training is renewed." where the answer names none.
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
        return array_map(self::outOfDateLine(...), $holding->unmetNeeds);
    }

    /**
     * The line of one certification the holder lacks, by why it does not count.
     *
     * @param  UnmetNeed  $need  The need, as the API answers it.
     */
    private static function outOfDateLine(UnmetNeed $need): string
    {
        $reason = $need->reason instanceof UnmetNeedReason ? $need->reason : UnmetNeedReason::tryFrom($need->reason);
        $notHeld = 'Training out of date: they do not hold '.$need->name.'.';
        if ($reason === UnmetNeedReason::NeverHeld) {
            return $notHeld;
        }
        if ($reason === UnmetNeedReason::Deleted) {
            return 'Training out of date: '.$need->name.' was deleted.';
        }
        if ($need->since === null) {
            return $notHeld;
        }
        $day = MembershipWords::day($need->since);

        return match ($reason) {
            UnmetNeedReason::Expired, UnmetNeedReason::Lapsed => 'Training out of date: '.$need->name.' ran out on '.$day.'.',
            UnmetNeedReason::Revoked => 'Training out of date: '.$need->name.' was revoked on '.$day.'.',
            null => 'Training out of date: '.$need->name.' stopped counting on '.$day.'.',
        };
    }

    /**
     * The line of the day the holding stops unless a certification due for renewal is renewed; null where
     * none is due.
     *
     * @param  GivenRole  $holding  The holding, as the API answers it.
     */
    public static function stops(GivenRole $holding): ?string
    {
        if ($holding->stopsOn === null) {
            return null;
        }
        $names = array_map(static fn (NeededCertification $certification): string => $certification->name, $holding->stopsOnCertifications);
        $day = MembershipWords::day($holding->stopsOn);
        if ($names === []) {
            return 'Stops on '.$day.' unless its training is renewed.';
        }
        if (count($names) === 1) {
            return 'Stops on '.$day.' unless '.$names[0].' is renewed.';
        }
        $last = array_pop($names);

        return 'Stops on '.$day.' unless '.implode(', ', $names).' and '.$last.' are renewed.';
    }
}
