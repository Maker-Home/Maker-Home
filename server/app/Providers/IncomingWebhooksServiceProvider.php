<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Services\IncomingWebhooks\IncomingWebhookPathResolver;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\ProviderDependents;
use App\Support\Api\PathRecords;
use App\Support\Integrations\InstalledProvider;
use Illuminate\Support\ServiceProvider;

/**
 * The incoming webhooks part (docs/design.md INT-9, OPS-13, D164): the webhook queue, its door, the job
 * that works it in order for each record, and its log and replay. A provider with calls still waiting or
 * failed on the queue is one something depends on, so it is not switched off.
 */
final class IncomingWebhooksServiceProvider extends ServiceProvider
{
    /**
     * Resolve `incomingWebhookId`, and say when the queue still depends on a provider.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('incomingWebhookId', fn (): PathRecordResolver => $this->app->make(IncomingWebhookPathResolver::class));
        $this->app->make(ProviderDependents::class)->add(function (InstalledProvider $provider): ?string {
            $unfinished = $provider->recordId === null ? 0 : $this->app->make(IncomingWebhookRows::class)->unfinished($provider->recordId);

            return $unfinished === 0 ? null : "{$unfinished} of its incoming calls are still waiting or failed on the webhook queue.";
        });
    }
}
