<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\HookAnnouncer;
use App\Contracts\Hooks\HookListener;
use App\Contracts\Hooks\HostResolver;
use App\Contracts\Hooks\OutboundHttp;
use App\Contracts\PathRecordResolver;
use App\Services\Hooks\CheckedOutboundHttp;
use App\Services\Hooks\HookFanOut;
use App\Services\Hooks\HookOutbox;
use App\Services\Hooks\OutboxHookAnnouncer;
use App\Services\Hooks\SystemHostResolver;
use App\Services\Hooks\WebhookDeliveries;
use App\Services\Hooks\WebhookDeliveryPathResolver;
use App\Services\Hooks\WebhookSender;
use App\Services\Hooks\WebhookSubscriptionPathResolver;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Api\PathRecords;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Hooks\HookDeliveryWebhook;
use App\Support\Hooks\HookListeners;
use App\Support\Hooks\HookQueue;
use App\Support\Hooks\OutboundHttpSettings;
use App\Support\Secrets\Keyring;
use App\Support\SettingDeclarations;
use App\Support\Settings\EncryptedColumnCensus;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Database\ConnectionResolverInterface;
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
 * their checks, `webhookSubscriptionId` and `webhookDeliveryId` resolved, the signing secrets counted for
 * re-encryption, and the delivery to a receiver declared for the contract.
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
        $this->app->singleton(HookAnnouncer::class, OutboxHookAnnouncer::class);
    }

    /**
     * Declare the settings of calls out, resolve the two path ids, count the signing secrets, and declare
     * the delivery for the contract.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (OutboundHttpSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks->add(OutboundHttpSettings::TIMEOUT_SECONDS, SettingChecks::atLeast(1));
        $checks->add(OutboundHttpSettings::MAX_BYTES, SettingChecks::atLeast(1024));
        $checks->add(OutboundHttpSettings::PRIVATE_HOSTS, OutboundHttpSettings::privateHostsCheck());

        $paths = $this->app->make(PathRecords::class);
        $paths->register('webhookSubscriptionId', fn (): PathRecordResolver => $this->app->make(WebhookSubscriptionPathResolver::class));
        $paths->register('webhookDeliveryId', fn (): PathRecordResolver => $this->app->make(WebhookDeliveryPathResolver::class));

        // Once every part has booted, so the settings' own store stays the first the command walks.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('webhookSigningSecrets', fn (): EncryptedColumnCensus => new EncryptedColumnCensus(
                'Outgoing webhook signing secrets', 'webhook_subscriptions', 'public_id', 'encrypted_signing_secret',
                WebhookSubscriptions::purpose(), $this->app->make(Keyring::class), $this->app->make(ConnectionResolverInterface::class),
            ));
        });

        $this->app->make(OutgoingWebhooks::class)->declare(HookDeliveryWebhook::declaration());
    }
}
