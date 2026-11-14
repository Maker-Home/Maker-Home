<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\IncomingWebhooks\SenderCallIds;
use App\Contracts\PathRecordResolver;
use App\Jobs\IncomingWebhooks\PurgeIncomingWebhooks;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookPathResolver;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use App\Services\IncomingWebhooks\SenderCallIdColumn;
use App\Services\Integrations\ProviderDependents;
use App\Services\Integrations\ProviderResumption;
use App\Support\Api\PathRecords;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\Integrations\InstalledProvider;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The incoming webhooks part (docs/design.md INT-9, OPS-13, D164): the webhook queue, its door, the job
 * that works it in order for each record, and its log and replay. A provider with calls still waiting or
 * failed on the queue is one something depends on, so it is not switched off; a provider handed out again
 * has the jobs of its waiting calls pushed; a job that fails for good has the call it was on settled; and
 * the calls that are done with are purged daily by age.
 */
final class IncomingWebhooksServiceProvider extends ServiceProvider
{
    /**
     * Bind the question whether the sender's id is kept, asked once a process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SenderCallIds::class, SenderCallIdColumn::class);
    }

    /**
     * Declare the settings, resolve `incomingWebhookId`, say when the queue still depends on a provider,
     * push the waiting calls' jobs when it is handed out again, settle a failed job's call, and schedule
     * the purge.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (IncomingWebhookSettings::declarations() as $declaration) {
            $settings->declare($declaration);
            $checks->add($declaration->name, SettingChecks::atLeast($declaration->name === IncomingWebhookSettings::REFUSED_BODY_BYTES ? 0 : 1));
        }

        $this->app->make(PathRecords::class)->register('incomingWebhookId', fn (): PathRecordResolver => $this->app->make(IncomingWebhookPathResolver::class));
        $this->app->make(ProviderDependents::class)->add(function (InstalledProvider $provider): ?string {
            $unfinished = $provider->recordId === null ? 0 : $this->app->make(IncomingWebhookRows::class)->unfinished($provider->recordId);

            return $unfinished === 0 ? null : "{$unfinished} of its incoming calls are still waiting or failed on the webhook queue.";
        });
        $this->app->make(ProviderResumption::class)->add(function (InstalledProvider $provider): void {
            if ($provider->recordId === null || ! $provider->hasAddress()) {
                return;
            }
            foreach ($this->app->make(IncomingWebhookRows::class)->waitingRecords($provider->recordId) as $recordKey) {
                $this->app->make(Dispatcher::class)->dispatch(new WorkIncomingWebhooks($provider->id->value, $recordKey));
            }
        });
        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $command = $event->job->payload()['data']['command'] ?? null;
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [WorkIncomingWebhooks::class]]) : null;
            if ($job instanceof WorkIncomingWebhooks) {
                $this->app->make(IncomingWebhookWorker::class)->giveUp($job->providerId, $job->recordKey, 'it failed with '.$event->exception::class.'.');
            }
        });

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeIncomingWebhooks::class)->daily();
        });
    }
}
