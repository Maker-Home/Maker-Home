<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\BackupDestination;
use App\Contracts\Capabilities\ChallengeProvider;
use App\Contracts\Capabilities\ImportSource;
use App\Contracts\Capabilities\MessageTransport;
use App\Contracts\Capabilities\PaymentProvider;
use App\Contracts\Capabilities\Provider;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageProvider;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ProviderState;
use App\Enums\Integrations\ProviderWork;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;

/**
 * The provider registry (docs/design.md section 6.1, INT-2, INT-11, INT-12, INT-13, INT-15): the one
 * place the core finds providers and is handed one. The core never names a provider (P3): it asks for
 * the providers of a capability, reads what each declares, and is handed one by what it found.
 *
 * Installed providers are the folders {@see ProviderFolders} reads, each with its record if it has one.
 * The core is handed a provider only when it fits the contracts this server has, only when its folder is
 * the one an admin accepted (SEC-25), only when its state takes the work asked for ({@see ProviderWork},
 * INT-15: new work to one in use, work on what it has to one closing too, questions about the past to one
 * history only too), and only inside the guard for its contract, which turns any failure into a recorded
 * fault and a refusal. The provider is made afresh for each hand-out, by the container, with its context:
 * its settings as saved, secrets decrypted, and its own store; the log and Laravel's HTTP client it is
 * given are its own, with no way to the container. Its own test can be run in any state, so an
 * admin can test it before enabling it. A provider's incoming calls are taken in any state but off, since
 * a call about the past is one a provider winding down still answers.
 *
 * On a developer's machine the guard fails closed: a provider fits there only when it is a development
 * provider or its manifest declares it local and names no way out ({@see ProviderFolders::runsOnDevelopment()}).
 * Any other does not fit, whatever an admin gave it: it is listed with the reason, cannot be given in
 * use, and is handed to nothing, so no worker there sends through it (OPS-6). The machine
 * runs on the development providers instead.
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
     * @param  RuntimeEnvironment  $environment  Whether this is a developer's machine.
     * @param  ProviderLog  $log  The log a provider is given where it names the log.
     * @param  Repository  $cache  Where each provider's memory is kept.
     * @param  AfterTransactions  $after  Writes a provider's memory outside any transaction.
     * @param  UnfitProviderReports  $unfit  Reports, once while it holds, a provider in use that is
     *                                       handed to nothing.
     * @param  ProviderClaims  $claims  Where a provider's claims are taken, at once.
     * @param  ProviderFaults  $faults  Records a payment provider's refusal whose own words were held back.
     */
    public function __construct(
        private ProviderFolders $folders,
        private ProviderRecords $records,
        private ProviderIds $ids,
        private ProviderSettingValues $settings,
        private ProviderStores $stores,
        private ProviderGuard $guard,
        private Container $container,
        private RuntimeEnvironment $environment,
        private ProviderLog $log,
        private Repository $cache,
        private AfterTransactions $after,
        private UnfitProviderReports $unfit,
        private ProviderClaims $claims,
        private ProviderFaults $faults,
    ) {}

    /**
     * Every installed provider, in name order.
     *
     * @return list<InstalledProvider>
     */
    public function installed(): array
    {
        $records = $this->records->byName();
        $development = $this->environment->name === EnvironmentName::Local;
        $installed = [];
        foreach ($this->folders->found() as $found) {
            $held = $development && $found->unfit === null && ! ProviderFolders::runsOnDevelopment($found);
            $heldReason = $held ? 'It is not a development provider and does not declare that it reaches nothing outside this machine, and this is a developer\'s machine, which runs on fake providers (OPS-6).' : null;
            $record = $records[$found->manifest->name] ?? null;
            if ($record === null) {
                $installed[] = new InstalledProvider($found->manifest, $this->ids->forName($found->manifest->name), ProviderState::Off, null, $heldReason ?? $found->unfit, $found->manifestHash, false, $held);

                continue;
            }
            $changed = ! $held && $found->unfit === null && $record->state->isHanded() && $record->manifest_hash !== $found->manifestHash;
            $unfit = $changed
                ? "Its folder is not the one an admin accepted (version {$record->manifest_version} then, {$found->manifest->version} now): give it its state again to accept it."
                : $heldReason ?? $found->unfit;
            $installed[] = new InstalledProvider($found->manifest, $record->publicId(), $record->state, $record->id, $unfit, $found->manifestHash, $changed, $held);
        }

        return $installed;
    }

    /**
     * An installed provider, by its id. One that is not found sends the folders to be read again, once,
     * so a provider placed while this process runs is found too.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?InstalledProvider
    {
        foreach ([false, true] as $again) {
            if ($again) {
                $this->folders->readAgain();
            }
            foreach ($this->installed() as $provider) {
                if ($provider->id->value === $publicId) {
                    return $provider;
                }
            }
        }

        return null;
    }

    /**
     * The providers of a capability the core may be handed now for some work: those that fit and whose
     * state takes it. One whose state takes it and that does not fit is left out and reported, once while
     * it holds ({@see UnfitProviderReports}).
     *
     * @param  Capability  $capability  The capability.
     * @param  ProviderWork  $work  What they are wanted for; new work unless the caller says otherwise.
     * @return list<InstalledProvider>
     */
    public function ofCapability(Capability $capability, ProviderWork $work = ProviderWork::New): array
    {
        $handed = [];
        foreach ($this->installed() as $provider) {
            if ($provider->manifest->capability !== $capability || ! $work->allowedIn($provider->state)) {
                continue;
            }
            if ($provider->unfit !== null) {
                $this->unhanded($provider);

                continue;
            }
            $handed[] = $provider;
        }

        return $handed;
    }

    /**
     * A message transport, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderWork  $work  What it is wanted for; new work unless the caller says otherwise.
     * @return MessageTransport|Refusal A refusal with code `interfaceVersionMismatch` for one that does not
     *                                  fit, `unavailable` for one whose state does not take the work or
     *                                  that could not be made.
     */
    public function messageTransport(InstalledProvider $provider, ProviderWork $work = ProviderWork::New): MessageTransport|Refusal
    {
        $made = $this->make($provider, Capability::MessageTransport, $work);

        return $made instanceof MessageTransport ? new GuardedMessageTransport($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * An import source, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderWork  $work  What it is wanted for; new work unless the caller says otherwise.
     * @return ImportSource|Refusal As {@see MessageTransport()}.
     */
    public function importSource(InstalledProvider $provider, ProviderWork $work = ProviderWork::New): ImportSource|Refusal
    {
        $made = $this->make($provider, Capability::ImportSource, $work);

        return $made instanceof ImportSource ? new GuardedImportSource($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * A challenge provider, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderWork  $work  What it is wanted for; new work unless the caller says otherwise.
     * @return ChallengeProvider|Refusal As {@see MessageTransport()}.
     */
    public function challengeProvider(InstalledProvider $provider, ProviderWork $work = ProviderWork::New): ChallengeProvider|Refusal
    {
        $made = $this->make($provider, Capability::ChallengeProvider, $work);

        return $made instanceof ChallengeProvider ? new GuardedChallengeProvider($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * A backup destination, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderWork  $work  What it is wanted for; new work unless the caller says otherwise.
     * @return BackupDestination|Refusal As {@see MessageTransport()}.
     */
    public function backupDestination(InstalledProvider $provider, ProviderWork $work = ProviderWork::New): BackupDestination|Refusal
    {
        $made = $this->make($provider, Capability::BackupDestination, $work);

        return $made instanceof BackupDestination ? new GuardedBackupDestination($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * A storage provider, guarded.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderWork  $work  What it is wanted for: a new file is new work, opening or removing a
     *                              file it keeps is a question about the past.
     * @return StorageProvider|Refusal As {@see MessageTransport()}.
     */
    public function storageProvider(InstalledProvider $provider, ProviderWork $work = ProviderWork::New): StorageProvider|Refusal
    {
        $made = $this->make($provider, Capability::StorageProvider, $work);

        return $made instanceof StorageProvider ? new GuardedStorageProvider($this->guard, $provider, $made) : $this->refusalOf($made);
    }

    /**
     * A payment provider, guarded: the one wrapper the core is handed, which also carries the calls of
     * every ability that adds some, each made only of a provider that declares it. Its type is the
     * wrapper's, so the core reaches those calls after asking the provider what it declares, and never by
     * the provider's own class. A provider that declares such an ability and does not implement its
     * interface does not fit what it declares.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderWork  $work  What it is wanted for: a checkout and a newly saved method are new
     *                              work, a charge on a saved method ongoing, a refund or a read of a
     *                              charge the past.
     * @return GuardedPaymentProvider|Refusal As {@see MessageTransport()}: one that does not implement
     *                                        an ability it declares does not fit, and is refused with
     *                                        code `interfaceVersionMismatch`.
     */
    public function paymentProvider(InstalledProvider $provider, ProviderWork $work = ProviderWork::New): GuardedPaymentProvider|Refusal
    {
        $made = $this->make($provider, Capability::PaymentProvider, $work);
        if (! $made instanceof PaymentProvider) {
            return $this->refusalOf($made);
        }

        return $this->guardedPayments($provider, $made);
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
        $made = $this->make($provider, null, ProviderWork::Past);

        $words = $made instanceof PaymentProvider ? new PaymentProviderWords($this->faults, $provider) : null;

        return $made instanceof WebhookReceiver ? new GuardedWebhookReceiver($this->guard, $provider, $made, $words) : $this->refusalOf($made);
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
        $made = $this->make($provider, null, null);
        if (! $made instanceof Provider) {
            return $this->refusalOf($made);
        }
        if ($made instanceof PaymentProvider) {
            return $this->guardedPayments($provider, $made)->selfTest();
        }
        $capability = $provider->manifest->capability->value;

        return $this->guard->call($provider, $capability.'.selfTest', static fn (): SelfTestOutcome|Refusal => $made->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * A payment provider in its guarded wrapper, the one way the core is handed one.
     *
     * @param  InstalledProvider  $provider  Which provider it is.
     * @param  PaymentProvider  $made  The provider itself.
     */
    private function guardedPayments(InstalledProvider $provider, PaymentProvider $made): GuardedPaymentProvider
    {
        return new GuardedPaymentProvider($this->guard, $provider, $made, $this->log, new PaymentProviderWords($this->faults, $provider), $this->secretsOf($provider));
    }

    /**
     * Make a provider, inside the guard.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ?Capability  $capability  The capability the core asks for; null when any will do.
     * @param  ?ProviderWork  $work  What it is wanted for; null for its own test, in any state.
     *
     * @throws \LogicException When a provider with no record would be made, which no caller does.
     */
    private function make(InstalledProvider $provider, ?Capability $capability, ?ProviderWork $work): Provider|Refusal
    {
        $fits = $provider->fits();
        if ($fits instanceof Refusal) {
            if ($work !== null && $work->allowedIn($provider->state)) {
                $this->unhanded($provider);
            }

            return $fits;
        }
        if ($capability !== null && $provider->manifest->capability !== $capability) {
            return new Refusal(RefusalCode::NotFound, 'That provider is of another capability.', "The core asked for a {$capability->value}.");
        }
        if ($work !== null && ! $work->allowedIn($provider->state)) {
            return $provider->state === ProviderState::Off
                ? new Refusal(RefusalCode::Unavailable, "The {$provider->name()} provider is off.", 'A provider that is off is handed to nothing.')
                : new Refusal(RefusalCode::Unavailable, "The {$provider->name()} provider is being wound down and takes on nothing of this kind.", "A provider that is {$provider->state->value} is not handed this work (INT-15).");
        }
        if ($provider->recordId === null) {
            throw new \LogicException("The provider {$provider->name()} has no record, so it has never been changed and is off.");
        }
        $context = new ProviderContext($provider->name(), $this->settings->settingsOf($provider), $this->stores->for($provider->recordId), new OwnProviderCache($this->cache, $this->after, $provider->recordId, $this->claims));
        /** @var class-string $class The manifest's class, which {@see InstalledProvider::fits()} found. */
        $class = $provider->manifest->class;
        $this->container->when(ProviderFolders::classesOf($class))->needs(LoggerInterface::class)->give(fn (): ProviderLog => $this->log->for($provider->name()));
        // The container's HTTP client carries the event dispatcher, which makes any service from a class
        // name; a provider's own is made with none.
        $this->container->when(ProviderFolders::classesOf($class))->needs(Factory::class)->give(static fn (): Factory => new Factory);

        return $this->guard->call(
            $provider,
            $provider->manifest->capability->value.'.make',
            fn (): mixed => $this->container->make($provider->manifest->class, ['context' => $context]),
            static fn (mixed $made): bool => $made instanceof Provider,
        );
    }

    /**
     * The values of a provider's secret settings that are set, which nothing it hands a payer's browser
     * may carry (SEC-4).
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return list<string>
     */
    private function secretsOf(InstalledProvider $provider): array
    {
        $settings = $this->settings->settingsOf($provider);
        $secrets = [];
        foreach ($provider->manifest->settings as $setting) {
            $value = $setting->secret ? $settings->text($setting->key) : null;
            if ($value !== null && $value !== '') {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }

    /**
     * Report that a provider whose state takes work is handed to nothing because it does not fit: what an
     * admin enabled has stopped, and an admin should look (INT-12, SEC-25, OPS-6). It is one fault while
     * it holds, however often the provider is looked for.
     *
     * @param  InstalledProvider  $provider  The provider, which does not fit.
     */
    private function unhanded(InstalledProvider $provider): void
    {
        $this->unfit->report($provider);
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
