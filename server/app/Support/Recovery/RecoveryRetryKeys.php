<?php

declare(strict_types=1);

namespace App\Support\Recovery;

/**
 * The origin keys of the retries of a case's charge (docs/design.md PAY-16, PAY-21, PAY-9): every retry is
 * ordered under a key made from the case and what the retry is for, so the same retry ordered twice, by a
 * job run twice, a double press or two admins at once, is one charge. A key begins with the part's word,
 * since a charge's origin key is unique across every part.
 */
final readonly class RecoveryRetryKeys
{
    /** The word every key of the part begins with. */
    public const string PREFIX = 'recoveryRetry:';

    /**
     * The key of the retry the schedule makes on one day after the case opened.
     *
     * @param  string  $caseId  The case's public id.
     * @param  int  $day  The day after it opened.
     */
    public static function onDay(string $caseId, int $day): string
    {
        return self::PREFIX.$caseId.':day'.$day;
    }

    /**
     * The key of the retry made when a method became the payer's saved one.
     *
     * @param  string  $caseId  The case's public id.
     * @param  string  $methodId  The saved method's public id.
     */
    public static function onSavedMethod(string $caseId, string $methodId): string
    {
        return self::PREFIX.$caseId.':method:'.$methodId;
    }

    /**
     * The key of a retry an admin orders, one after each charge of the case: a second order before that
     * one is settled answers it, and one after it failed is a retry of its own.
     *
     * @param  string  $caseId  The case's public id.
     * @param  ?string  $lastChargeId  The public id of the case's latest charge; null for a case that has none.
     */
    public static function byHand(string $caseId, ?string $lastChargeId): string
    {
        return self::PREFIX.$caseId.':after:'.($lastChargeId ?? 'none');
    }

    /**
     * Whether a key is of a retry the schedule made on a day after its case opened ({@see onDay()}),
     * whatever the days of the schedule are now.
     *
     * @param  ?string  $key  The origin key.
     */
    public static function isScheduled(?string $key): bool
    {
        return $key !== null && preg_match('/^recoveryRetry:[A-Za-z0-9]+:day[0-9]+$/', $key) === 1;
    }

    /**
     * The case a key is a retry of; null for a key that is not one of the part's.
     *
     * @param  ?string  $key  The origin key.
     */
    public static function caseOf(?string $key): ?string
    {
        if ($key === null || preg_match('/^recoveryRetry:([A-Za-z0-9]+):/', $key, $match) !== 1) {
            return null;
        }

        return $match[1];
    }
}
