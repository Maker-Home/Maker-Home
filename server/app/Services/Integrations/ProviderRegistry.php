<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\BackupDestination;
use App\Contracts\Capabilities\ChallengeProvider;
use App\Contracts\Capabilities\ImportSource;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\Provider;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ProviderState;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Contracts\Container\Container;

/**
 * The provider registry (docs/design.md section 6.1, INT-2, INT-11, INT-12, INT-13, INT-15): the one
 * place the core finds providers and is handed one. The core never names a provider (P3): it asks for
 * the providers of a capability, reads what each declares, and is handed one by what it found.
 *
 * Installed providers are the folders {@see ProviderFolders} reads, each with its record if it has one.
 * The core is handed a provider only when it fits the contracts this server has, only when it is not
 * off, and only inside the guard for its contract, which turns any failure into a recorded fault and a
 * refusal. The provider is made afresh for each hand-out, by the container, with its context: its
 * settings as saved, secrets decrypted, and its own store. Its own test can be run in any state, so an
 * admin can test it before enabling it.
 */
final readonly class ProviderRegistry
{
    /**
     * @param  ProviderFolders  $folders  The provider folders.
     * @param  ProviderRecords  $records  Their records.
     * @param  ProviderIds  $ids  The ids of those with no record yet.
     * @param  ProviderSettingValues  $settings  Their settings.
     * @param  ProviderStores  $stores  Their own stores.
     * @param  ProviderGuard  $guard  The boundary of every call.
     * @param  Container  $container  Makes a provider of the class its manifest names.
     */
    public function __construct(
        private ProviderFolders $folders,
        private ProviderRecords $records,
        private ProviderIds $ids,
        private ProviderSettingValues $settings,
        private ProviderStores $stores,
        private ProviderGuard $guard,
        private Container $container,
    ) {}

    /**
     * Every installed provider, in name order.
     *
     * @return list<InstalledProvider>
     */
    public function installed(): array
    {
        $records = $this->records->byName();
        $installed = [];
        foreach ($this->folders->found() as $found) {
            $record = $records[$found->manifest->name] ?? null;
            $installed[] = $record === null
                ? new InstalledProvider($found->manifest, $this->ids->forName($found->manifest->name), ProviderState::Off, null, $found->unfit)
                : new InstalledProvider($found->manifest, $record->publicId(), $record->state, $record->id, $found->unfit);
        }

        return $installed;
    }

    /**
     * An installed provider, by its id.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?InstalledProvider
    {
        foreach ($this->installed() as $provider) {
            if ($provider->id->value === $publicId) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * The providers of a capability the core may be handed now: those that fit and are not off.
     *
     * @param  Capability  $capability  The capability.
     * @return list<InstalledProvider>
     */
    public function ofCapability(Capability $capability): array
    {
        return array_values(array_filter(
            $this->installed(),
            static fn (InstalledProvider $provider): bool => $provider->manifest->capability === $capability && $provider->unfit === null && $provider->state->isHanded(),
        ));
    }

    /**
     * A message transport, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return MessageTransport|Refusal A refusal with code `interfaceVersionMismatch` for one that does not
     *                                  fit, `unavailable` for one that is off or could not be made.
     */
    public function messageTransport(InstalledProvider $provider): MessageTransport|Refusal
    {
        $made = $this->make($provider, Capability::MessageTransport, false);

        return $made instanceof MessageTransport ? new GuardedMessageTransport($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * An import source, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return ImportSource|Refusal As {@see MessageTransport()}.
     */
    public function importSource(InstalledProvider $provider): ImportSource|Refusal
    {
        $made = $this->make($provider, Capability::ImportSource, false);

        return $made instanceof ImportSource ? new GuardedImportSource($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * A challenge provider, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return ChallengeProvider|Refusal As {@see MessageTransport()}.
     */
    public function challengeProvider(InstalledProvider $provider): ChallengeProvider|Refusal
    {
        $made = $this->make($provider, Capability::ChallengeProvider, false);

        return $made instanceof ChallengeProvider ? new GuardedChallengeProvider($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * A backup destination, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return BackupDestination|Refusal As {@see MessageTransport()}.
     */
    public function backupDestination(InstalledProvider $provider): BackupDestination|Refusal
    {
        $made = $this->make($provider, Capability::BackupDestination, false);

        return $made instanceof BackupDestination ? new GuardedBackupDestination($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * The receiver of a provider that receives calls, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return WebhookReceiver|Refusal A refusal with code `notFound` for one that receives no calls;
     *                                 otherwise as {@see MessageTransport()}.
     */
    public function webhookReceiver(InstalledProvider $provider): WebhookReceiver|Refusal
    {
        if (! $provider->receivesCalls()) {
            return new Refusal(RefusalCode::NotFound, 'That provider receives no calls.', 'The provider\'s manifest declares no webhook.');
        }
        $made = $this->make($provider, null, false);

        return $made instanceof WebhookReceiver ? new GuardedWebhookReceiver($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * Run a provider's own test, in any state, guarded. It has a record by now: running its test is a
     * change an admin makes.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return SelfTestOutcome|Refusal A refusal with code `interfaceVersionMismatch` for one that does not
     *                                 fit; `unavailable` for a fault; `addressRefused` from the provider.
     */
    public function selfTest(InstalledProvider $provider): SelfTestOutcome|Refusal
    {
        $made = $this->make($provider, null, true);
        if (! $made instanceof Provider) {
            return $this->refusalOf($made);
        }
        $capability = $provider->manifest->capability->value;

        return $this->guard->call($provider, $capability.'.selfTest', static fn (): SelfTestOutcome|Refusal => $made->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Make a provider, inside the guard.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ?Capability  $capability  The capability the core asks for; null when any will do.
     * @param  bool  $anyState  Whether a provider that is off is made too.
     *
     * @throws \LogicException When a provider with no record would be made, which no caller does.
     */
    private function make(InstalledProvider $provider, ?Capability $capability, bool $anyState): Provider|Refusal
    {
        $fits = $provider->fits();
        if ($fits instanceof Refusal) {
            return $fits;
        }
        if ($capability !== null && $provider->manifest->capability !== $capability) {
            return new Refusal(RefusalCode::NotFound, 'That provider is of another capability.', "The core asked for a {$capability->value}.");
        }
        if (! $anyState && ! $provider->state->isHanded()) {
            return new Refusal(RefusalCode::Unavailable, "The {$provider->name()} provider is off.", 'A provider that is off is handed to nothing.');
        }
        if ($provider->recordId === null) {
            throw new \LogicException("The provider {$provider->name()} has no record, so it has never been changed and is off.");
        }
        $context = new ProviderContext($provider->name(), $this->settings->settingsOf($provider), $this->stores->for($provider->recordId));

        return $this->guard->call(
            $provider,
            $provider->manifest->capability->value.'.make',
            fn (): mixed => $this->container->make($provider->manifest->class, ['context' => $context]),
            static fn (mixed $made): bool => $made instanceof Provider,
        );
    }

    /**
     * The refusal of a provider that was not made as asked.
     *
     * @param  Provider|Refusal  $made  What making it gave.
     */
    private function refusalOf(Provider|Refusal $made): Refusal
    {
        return $made instanceof Refusal
            ? $made
            : new Refusal(RefusalCode::InterfaceVersionMismatch, 'That provider does not implement what was asked of it.', 'The provider\'s class does not implement the contract asked for.');
    }
}
