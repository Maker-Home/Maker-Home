<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\HookAnnouncer;
use App\Contracts\Hooks\BuildingHttp;
use App\Contracts\Hooks\HookListener;
use App\Contracts\Hooks\HostResolver;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\Hooks\ReadWebhookSubscription;
use App\Http\Resources\Hooks\WebhookSubscription as WebhookSubscriptionResource;
use App\Jobs\Hooks\PurgeHookLog;
use App\Listeners\Hooks\FailDeliveryOfFailedJob;
use App\Models\Hooks\WebhookSubscription;
use App\Services\Audit\AuditRecordNames;
use App\Services\Hardware\HardwareHealth;
use App\Services\Hardware\HardwareKeySend;
use App\Services\Hooks\CheckedBuildingHttp;
use App\Services\Hooks\CheckedOutboundHttp;
use App\Services\Hooks\HardwareSubscriptions;
use App\Services\Hooks\HookFanOut;
use App\Services\Hooks\HookOutbox;
use App\Services\Hooks\OutboxHookAnnouncer;
use App\Services\Hooks\SystemHostResolver;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookDeliveryPathResolver;
use App\Services\Hooks\WebhookSender;
use App\Services\Hooks\WebhookSigningSecrets;
use App\Services\Hooks\WebhookSubscriptionPathResolver;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Hooks\HookDeliveryWebhook;
use App\Support\Hooks\HookListeners;
use App\Support\Hooks\HookLogSettings;
use App\Support\Hooks\HookQueue;
use App\Support\Hooks\OutboundHttpSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The hooks part (docs/design.md INT-7, INT-8, SEC-65, ADM-5): the hook announcer with its outbox, the
 * fan-out to each part's listeners and each outgoing subscription, the signed deliveries and their log,
 * and the one way the server calls an address from a setting or a person.
 *
 * A part registers a listener for a hook in its own service provider's `boot()`:
 *
 *     $this->app->make(HookListeners::class)->listen(HookName::PersonCreated, WelcomeNewPerson::class);
 *
 * Here the announcer, the call out and its resolver are bound, the settings of calls out declared with
 * their checks, `webhookSubscriptionId` and `webhookDeliveryId` resolved, the signing secrets registered for
 * re-encryption, the delivery to a receiver declared for the contract, a delivery whose job failed for
 * good failed with it, and the daily purge of the outbox and the delivery log scheduled, the log kept for
 * the days a setting gives.
 */
final class HooksServiceProvider extends ServiceProvider
{
    /**
     * Bind the announcer, the call out, the resolver and the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(HookQueue::class, static fn (): HookQueue => new HookQueue);
        $this->app->singleton(HookListeners::class, fn (): HookListeners => new HookListeners(
            fn (string $listener): HookListener => $this->app->make($listener),
        ));
        $this->app->singleton(HookOutbox::class);
        $this->app->singleton(HookFanOut::class);
        $this->app->singleton(WebhookSubscriptions::class);
        $this->app->singleton(WebhookDeliveries::class);
        $this->app->singleton(WebhookSender::class);
        $this->app->singleton(HostResolver::class, SystemHostResolver::class);
        $this->app->singleton(OutboundHttp::class, CheckedOutboundHttp::class);
        // Only the sender of hooks, the report that places a piece's address and the send of a key are given the call into the building (SEC-65, HW-4).
        $this->app->when([WebhookSender::class, HardwareHealth::class, HardwareKeySend::class])->needs(BuildingHttp::class)->give(CheckedBuildingHttp::class);
        $this->app->singleton(HookAnnouncer::class, OutboxHookAnnouncer::class);
        $this->app->singleton(CheckedBuildingHttp::class);
        $this->app->singleton(CheckedOutboundHttp::class);
        $this->app->singleton(HardwareSubscriptions::class);
        $this->app->singleton(OutboxHookAnnouncer::class);
        $this->app->singleton(SystemHostResolver::class);
        $this->app->singleton(WebhookDeliveryPathResolver::class);
        $this->app->singleton(WebhookSigningSecrets::class);
        $this->app->singleton(WebhookSubscriptionPathResolver::class);
    }

    /**
     * Declare the settings of calls out and of the delivery log, resolve the two path ids and answer a
     * subscription as its read gives it for the check of a write's `If-Match`, register the signing secrets, declare the delivery for the contract, listen for a delivery's job failing, and
     * schedule the purge.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A subscription is named by the host of its URL, never its path or query, else by its hardware.
        $recordNames->addNamedBy(WebhookSubscription::class, $recordNames->withReference(WebhookSubscription::class, static fn (WebhookSubscription $subscription): ?string => $subscription->url === null ? null : (parse_url($subscription->url, PHP_URL_HOST) ?: null), ' for ', 'hardware_id'));
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (OutboundHttpSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::SysSettings);
        }
        $checks->add(OutboundHttpSettings::TIMEOUT_SECONDS, OutboundHttpSettings::timeoutCheck());
        $checks->add(OutboundHttpSettings::MAX_BYTES, SettingChecks::atLeast(1024));
        $checks->add(OutboundHttpSettings::PRIVATE_HOSTS, OutboundHttpSettings::privateHostsCheck());
        $settings->declare(HookLogSettings::declaration(), SettingGroup::SysSettings);
        $checks->add(HookLogSettings::DELIVERY_KEEP_DAYS, SettingChecks::atLeast(1));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('webhookSubscriptionId', fn (): PathRecordResolver => $this->app->make(WebhookSubscriptionPathResolver::class));
        $paths->register('webhookDeliveryId', fn (): PathRecordResolver => $this->app->make(WebhookDeliveryPathResolver::class));
        $paths->registerResource('webhookSubscriptionId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'webhookSubscriptionId', WebhookSubscription::class, ReadWebhookSubscription::class, fn (WebhookSubscription $subscription): WebhookSubscriptionResource => WebhookSubscriptionResource::of($subscription, $this->app->make(WebhookDeliveries::class)->lastDeliveredAt([$subscription->id])[$subscription->id] ?? null)));

        // Once every part has booted, so the settings' own store stays the first the command walks.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('webhookSigningSecrets', fn (): WebhookSigningSecrets => $this->app->make(WebhookSigningSecrets::class));
        });

        $this->app->make(OutgoingWebhooks::class)->declare(HookDeliveryWebhook::declaration());

        Event::listen(JobFailed::class, [FailDeliveryOfFailedJob::class, 'handle']);

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PurgeHookLog::class)->daily();
        });
    }
}
