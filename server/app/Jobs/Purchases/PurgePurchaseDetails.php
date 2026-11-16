<?php

declare(strict_types=1);

namespace App\Jobs\Purchases;

use App\Contracts\SettingsReader;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Purchases\PurchaseDetailsStore;
use App\Support\Purchases\PurchasesSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Purges what was typed for purchases that were left (docs/design.md PAY-2, AUD-1): once a purchase has
 * stopped being payable for the setting's time and no charge for it is still not settled, its details are
 * deleted. It decides no state: a purchase's state is worked out from the record alone.
 */
final class PurgePurchaseDetails extends QueuedJob
{
    /**
     * Purge them.
     *
     * @param  PurchaseDetailsStore  $details  The store.
     * @param  SettingsReader  $settings  How long they are kept.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(PurchaseDetailsStore $details, SettingsReader $settings, ClockInterface $clock, LoggerInterface $log): void
    {
        $before = CarbonImmutable::instance($clock->now())->subSeconds($settings->integer(PurchasesSettings::DETAILS_KEPT_SECONDS));
        $purged = $details->purgeEndedBefore($before);
        if ($purged > 0) {
            $log->info('What was typed for purchases left behind was purged', ['purged' => $purged]);
        }
    }
}
