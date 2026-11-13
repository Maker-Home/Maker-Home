<?php

declare(strict_types=1);

namespace App\Jobs\Hooks;

use App\Contracts\SettingsReader;
use App\Services\Hooks\HookOutbox;
use App\Services\Hooks\WebhookDeliveries;
use App\Support\Hooks\HookLogSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Removes the deliveries of outgoing webhooks kept longer than the setting keeps them, and then the
 * hooks in the outbox that have been fanned out and that no delivery names any more (docs/design.md
 * INT-7, INT-8, D154). The hooks part's service provider schedules it daily; it carries no data, so a run
 * is the same whenever it comes. It is not a queued job: the scheduler runs it in the tick, so the run row
 * the tick writes is the purge's own.
 */
final readonly class PurgeHookLog
{
    /**
     * Purge.
     *
     * @param  WebhookDeliveries  $deliveries  The delivery log.
     * @param  HookOutbox  $outbox  The outbox.
     * @param  SettingsReader  $settings  How many days a delivery is kept.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     *
     * @throws \InvalidArgumentException When the setting holds fewer than one day, which its check refuses.
     */
    public function handle(WebhookDeliveries $deliveries, HookOutbox $outbox, SettingsReader $settings, ClockInterface $clock, LoggerInterface $log): void
    {
        $keepDays = $settings->integer(HookLogSettings::DELIVERY_KEEP_DAYS);
        if ($keepDays < 1) {
            throw new \InvalidArgumentException('Deliveries are kept for a day at least.');
        }
        $removedDeliveries = $deliveries->purge(CarbonImmutable::instance($clock->now())->subDays($keepDays)->toDateTimeImmutable());
        $removedHooks = $outbox->purgeFannedOut();
        $log->info('Hook log purged', ['removedDeliveries' => $removedDeliveries, 'removedHooks' => $removedHooks, 'keepDays' => $keepDays]);
    }
}
