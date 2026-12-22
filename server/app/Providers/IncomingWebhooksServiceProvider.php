<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\IncomingWebhooks\WebhookEventIds;
use App\Contracts\PathRecordResolver;
use App\Enums\SettingGroup;
use App\Jobs\IncomingWebhooks\PurgeIncomingWebhooks;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\IncomingWebhooks\IncomingWebhookBodies;
use App\Services\IncomingWebhooks\IncomingWebhookDigestKey;
use App\Services\IncomingWebhooks\IncomingWebhookDoor;
use App\Services\IncomingWebhooks\IncomingWebhookPathResolver;
use App\Services\IncomingWebhooks\IncomingWebhookReplays;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\IncomingWebhooks\IncomingWebhookWorker;
use App\Services\IncomingWebhooks\SenderCallIdColumn;
use App\Services\Integrations\PluginDependents;
use App\Services\Integrations\PluginResumption;
use App\Support\Api\PathRecords;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * The incoming webhooks part (docs/design.md INT-9, OPS-13, D164): the webhook queue, its door, the job
 * that works it in order for each record, and its log and replay. A plugin with calls still waiting or
 * failed on the queue is one something depends on, so it is not switched off; a plugin handed out again
 * has the jobs of its waiting calls pushed; a job that fails for good has the call it began settled, and
 * a settling that throws is logged and lets the failed job be recorded all the same; the
 * calls that are done with are purged daily by age; and what is kept of a call, and the key a call's
 * record is digested under, are re-encryptable stores.
 */
final class IncomingWebhooksServiceProvider extends ServiceProvider
{
    /**
     * Bind the question whether the sender's id is kept, asked once a process, and the key a record is
     * digested under, read once a process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(WebhookEventIds::class, SenderCallIdColumn::class);
        $this->app->singleton(IncomingWebhookDigestKey::class);
        $this->app->singleton(IncomingWebhookBodies::class);
        $this->app->singleton(IncomingWebhookDoor::class);
        $this->app->singleton(IncomingWebhookPathResolver::class);
        $this->app->singleton(IncomingWebhookReplays::class);
        $this->app->singleton(IncomingWebhookRows::class);
        $this->app->singleton(IncomingWebhookWorker::class);
    }

    /**
     * Declare the settings, resolve `incomingWebhookId`, say when the queue still depends on a plugin,
     * push the waiting calls' jobs when it is handed out again, settle a failed job's call, schedule the
     * purge, and register what is kept of calls and the key of the records' digests as re-encryptable stores.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (IncomingWebhookSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
            $checks->add($declaration->name, SettingChecks::atLeast(1));
        }

        $this->app->make(PathRecords::class)->register('incomingWebhookId', fn (): PathRecordResolver => $this->app->make(IncomingWebhookPathResolver::class));
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            $unfinished = $plugin->recordId === null ? 0 : $this->app->make(IncomingWebhookRows::class)->unfinished($plugin->recordId);

            return $unfinished === 0 ? null : "It has {$unfinished} incoming calls waiting or failed on the webhook queue; disable it once they are settled.";
        });
        $this->app->make(PluginResumption::class)->add(function (InstalledPlugin $plugin): void {
            if ($plugin->recordId === null || ! $plugin->hasUrl()) {
                return;
            }
            foreach ($this->app->make(IncomingWebhookRows::class)->waitingRecords($plugin->recordId) as $recordKey) {
                $this->app->make(Dispatcher::class)->dispatch(new WorkIncomingWebhooks($plugin->id->value, $recordKey));
            }
        });
        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $command = $event->job->payload()['data']['command'] ?? null;
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [WorkIncomingWebhooks::class]]) : null;
            if (! $job instanceof WorkIncomingWebhooks) {
                return;
            }
            // Whatever settling throws is logged here, so the listeners after this one still record the failed job.
            try {
                $this->app->make(IncomingWebhookWorker::class)->giveUp($job->pluginId, $job->recordKey, $job->run, 'it failed with '.$event->exception::class.'.');
            } catch (\Throwable $thrown) {
                $this->app->make(LoggerInterface::class)->error('The call a failed job left undone could not be settled', ['pluginId' => $job->pluginId, 'run' => $job->run, 'exception' => $thrown::class]);
            }
        });

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeIncomingWebhooks::class)->daily();
        });

        // Once every part has booted, so the settings' own store stays the first the command walks.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('incomingWebhookBodies', fn (): IncomingWebhookBodies => $this->app->make(IncomingWebhookBodies::class));
            $this->app->make(ReencryptableStores::class)->add('incomingWebhookDigestKey', fn (): IncomingWebhookDigestKey => $this->app->make(IncomingWebhookDigestKey::class));
        });
    }
}
