<?php

declare(strict_types=1);

namespace App\Jobs\Services;

use App\Services\Memberships\MembershipDays;
use App\Services\Services\ServiceHoldingMoments;
use Psr\Log\LoggerInterface;

/**
 * Announces the moments of holdings of extra services that today brings (docs/design.md SVC-6, SVC-8),
 * once a day: a holding that will expire soon and will not renew, one that expired, and one with no unit
 * that ended as its member asked; each once, so a run started again by hand announces nothing twice. It
 * decides no state: where a holding stands is derived whether or not it has run.
 */
final readonly class AnnounceServiceMoments
{
    /**
     * Announce them.
     *
     * @param  ServiceHoldingMoments  $moments  The moments.
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ServiceHoldingMoments $moments, MembershipDays $days, LoggerInterface $log): void
    {
        $day = $days->today();
        $announced = $moments->announce($day);
        $log->info('Moments of service holdings announced', ['day' => $day, 'announced' => $announced]);
    }
}
