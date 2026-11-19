<?php

declare(strict_types=1);

namespace App\Jobs\Items;

use App\Services\Items\IncludedTerms;
use App\Services\Memberships\MembershipDays;
use Psr\Log\LoggerInterface;

/**
 * Covers again the included holdings of items that fall due today, and tells each one that is no longer
 * included (docs/design.md SVC-11), once an hour: on a shared billing day the membership's own renewal is
 * usually paid some time after the day begins, and its unit is covered once it is. A run started again
 * writes nothing twice. It decides no state: whether a holding is included, and where it stands, are
 * derived whether or not it has run.
 */
final readonly class CoverIncludedItems
{
    /**
     * Cover them.
     *
     * @param  IncludedTerms  $terms  The included terms.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(IncludedTerms $terms, MembershipDays $days, LoggerInterface $log): void
    {
        $day = $days->today();
        $covered = $terms->cover($day);
        $log->info('Included items covered', ['day' => $day, 'covered' => $covered]);
    }
}
