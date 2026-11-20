<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\EventPublisherInterface;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Contracts\Capabilities\PluginInterface;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Models\Integrations\PluginRecord;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\FoundPlugin;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\MissingPlugin;
use App\Support\Refusal;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;

/**
 * The plugin registry (docs/design.md section 6.1, INT-2, INT-11, INT-12, INT-13, INT-15): the one
 * place the core finds plugins and is handed one. The core never names a plugin (P3): it asks for
 * the plugins of a capability, reads what each declares, and is handed one by what it found.
 *
 * Installed plugins are the folders {@see PluginFolders} reads, each with its record if it has one.
 * The core is handed a plugin only when it fits the contracts this server has, only when its folder is
 * the one an admin accepted (SEC-25), only when its state takes the work asked for ({@see PluginWork},
 * INT-15: new work to one in use, work on what it has to one closing too, questions about the past to one
 * history only too), and only inside the guard for its contract, which turns any failure into a recorded
 * fault and a refusal. The plugin is made afresh for each hand-out, by the container, with its context:
 * its settings as saved, secrets decrypted, and its own store; the log and Laravel's HTTP client it is
 * given are its own, with no way to the container. Its own test can be run in any state, so an
 * admin can test it before enabling it. A plugin's incoming calls are taken in any state but off, since
 * a call about the past is one a plugin winding down still answers.
 *
 * On a developer's machine the guard fails closed: a plugin fits there only when it is a development
 * plugin or its manifest declares it local and names no way out ({@see PluginFolders::runsOnDevelopment()}).
 * Any other does not fit, whatever an admin gave it: it is listed with the reason, cannot be given in
 * use, and is handed to nothing, so no worker there sends through it (OPS-6). The machine
 * runs on the development plugins instead. A plugin that has a dev mode runs there in it (D278, D289),
 * of one of three sorts. One whose manifest names a dev mode setting fits, and that setting reads as on for
 * every call it makes, whatever is stored: it reaches only its company's test account. A production site
 * reads the same setting as off, whatever is stored, so it never runs a plugin in that mode; where the
 * site decides it, an admin cannot save it the other way ({@see PluginAdministration}), and a test run
 * leaves it to the test. One whose manifest says its dev mode is reading alone, which only a plugin whose
 * type of work cannot write may say ({@see PluginFolders::unfit()}), fits there and is used as it is,
 * as on any site. One whose manifest says in words which credentials a development site is to give it,
 * where its company marks no account as a test one, fits there too and is used by what is given: nothing
 * is forced and nothing checks them (D292). Elsewhere those words change nothing.
 */
final readonly class PluginRegistry
{
    /**
     * @param  PluginFolders  $folders  The plugin folders.
     * @param  PluginRecords  $records  Their records.
     * @param  PluginIds  $ids  The ids of those with no record yet.
     * @param  PluginSettingValues  $settings  Their settings.
     * @param  PluginStores  $stores  Their own stores.
     * @param  PluginGuard  $guard  The boundary of every call.
     * @param  Container  $container  Makes a plugin of the class its manifest names.
     * @param  RuntimeEnvironment  $environment  Whether this is a developer's machine.
     * @param  PluginLog  $log  The log a plugin is given where it names the log.
     * @param  Repository  $cache  Where each plugin's memory is kept.
     * @param  AfterTransactions  $after  Writes a plugin's memory outside any transaction.
     * @param  UnfitPluginReports  $unfit  Reports, once while it holds, a plugin in use that is
     *                                     handed to nothing.
     * @param  PluginClaims  $claims  Where a plugin's claims are taken, at once.
     * @param  PluginFaults  $faults  Records a payment plugin's refusal whose own words were held back, and an import source's refusal of a write of its roll.
     * @param  SettingsReader  $siteSettings  The site's settings, which an import source's guard reads on each write of its roll.
     */
    public function __construct(
        private PluginFolders $folders,
        private PluginRecords $records,
        private PluginIds $ids,
        private PluginSettingValues $settings,
        private PluginStores $stores,
        private PluginGuard $guard,
        private Container $container,
        private RuntimeEnvironment $environment,
        private PluginLog $log,
        private Repository $cache,
        private AfterTransactions $after,
        private UnfitPluginReports $unfit,
        private PluginClaims $claims,
        private PluginFaults $faults,
        private SettingsReader $siteSettings,
    ) {}

    /**
     * Every installed plugin, in name order.
     *
     * @return list<InstalledPlugin>
     */
    public function installed(): array
    {
        $records = $this->records->byName();
        $development = $this->environment->name === EnvironmentName::Local;
        $installed = [];
        foreach ($this->foundFor($records) as $found) {
            $readsOnly = $development && $found->unfit === null && $found->manifest->devModeReadsOnly;
            // D292: a plugin whose company marks no test account is used by the credentials its manifest says to give it; nothing checks them.
            $credentials = $development && $found->unfit === null ? $found->manifest->devModeCredentials : null;
            $devModeValue = $found->unfit !== null || $found->manifest->devModeSetting === null ? null : match ($this->environment->name) {
                EnvironmentName::Local => true,
                EnvironmentName::Production => false,
                EnvironmentName::Testing => null,
            };
            $held = $development && $found->unfit === null && ! $readsOnly && $credentials === null && $devModeValue === null && ! PluginFolders::runsOnDevelopment($found);
            // OPS-6: a development site runs on fake plugins, so one that may reach an outside system is held back here.
            $heldReason = $held ? 'No dev mode available. This plugin\'s developer did not give it a mode for development sites, so it is not used on this one. On a real server it is used as its state says.' : null;
            $record = $records[$found->manifest->name] ?? null;
            if ($record === null) {
                $installed[] = new InstalledPlugin($found->manifest, $this->ids->forName($found->manifest->name), PluginState::Off, null, $heldReason ?? $found->unfit, $found->manifestHash, false, $held, $devModeValue, $readsOnly, $credentials);

                continue;
            }
            $changed = ! $held && $found->unfit === null && $record->state->isHanded() && $record->manifest_hash !== $found->manifestHash;
            $unfit = $changed ? self::waitingForApproval($record->manifest_version, $found->manifest->version) : $heldReason ?? $found->unfit;
            $installed[] = new InstalledPlugin($found->manifest, $record->publicId(), $record->state, $record->id, $unfit, $found->manifestHash, $changed, $held, $devModeValue, $readsOnly, $credentials);
        }

        return $installed;
    }

    /**
     * The plugin folders as this process read them, read again first where the records say what they
     * do not: a plugin an admin gave a state it is handed in whose folder was not read, or whose folder
     * was read with another manifest than the one approved. So a long-running process, a worker above
     * all, that read the folders before an admin placed a plugin, put it in use or approved its update
     * in another process goes by the records as they are now, at its next question, with no restart
     * (INT-2). The folders are read again once for each change of the records
     * ({@see PluginFolders::readAgainFor()}): where they still disagree, the plugin is missing or waits
     * for approval, as {@see missing()} and {@see installed()} say, and they are not read again for it
     * until a record changes.
     *
     * @param  array<string, PluginRecord>  $records  Every record, by plugin name, as read now.
     * @return list<FoundPlugin>
     */
    private function foundFor(array $records): array
    {
        $found = $this->folders->found();
        $read = [];
        foreach ($found as $folder) {
            $read[$folder->manifest->name] = $folder->manifestHash;
        }
        $disagree = false;
        $said = [];
        foreach ($records as $name => $record) {
            $said[] = $name.':'.$record->state->value.':'.($record->manifest_hash ?? '');
            $disagree = $disagree || ($record->state->isHanded() && (! isset($read[$name]) || ($record->manifest_hash !== null && $record->manifest_hash !== $read[$name])));
        }
        if (! $disagree) {
            return $found;
        }
        sort($said, SORT_STRING);
        $this->folders->readAgainFor(implode("\n", $said));

        return $this->folders->found();
    }

    /**
     * Why a plugin whose folder changed since an admin gave it its state is handed nothing until one
     * approves the change, as its page and `mh plugins waiting` say it.
     *
     * @param  ?string  $approved  The version an admin approved; null where none was kept.
     * @param  string  $now  The version its folder holds now.
     */
    private static function waitingForApproval(?string $approved, string $now): string
    {
        $what = $approved === null || $approved === $now
            ? 'Its files changed since it was approved'
            : "It was updated (version {$approved} before, {$now} now)";

        return $what.', and an admin has not approved the update yet. Change its state to approve it: choosing the state it has now is enough.';
    }

    /**
     * Each plugin an admin gave a state it is handed in whose folder is not found, because an update
     * removed it or its manifest no longer reads (INT-12, R220). Each is reported, once while it holds,
     * as a plugin that does not fit is ({@see UnfitPluginReports::reportMissing()}), since what it was
     * given has stopped with nothing else to say so.
     *
     * @return list<MissingPlugin> In name order.
     */
    public function missing(): array
    {
        $records = $this->records->byName();
        $found = [];
        foreach ($this->foundFor($records) as $folder) {
            $found[$folder->manifest->name] = true;
        }
        ksort($records, SORT_STRING);
        $missing = [];
        foreach ($records as $name => $record) {
            if (isset($found[$name]) || ! $record->state->isHanded()) {
                continue;
            }
            $plugin = new MissingPlugin($name, $record->publicId(), $record->state, $record->id);
            $this->unfit->reportMissing($plugin);
            $missing[] = $plugin;
        }

        return $missing;
    }

    /**
     * An installed plugin, by its id. One that is not found sends the folders to be read again, once,
     * so a plugin placed while this process runs is found too.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?InstalledPlugin
    {
        foreach ([false, true] as $again) {
            if ($again) {
                $this->folders->readAgain();
            }
            foreach ($this->installed() as $plugin) {
                if ($plugin->id->value === $publicId) {
                    return $plugin;
                }
            }
        }

        return null;
    }

    /**
     * The plugins of a capability the core may be handed now for some work: those that fit and whose
     * state takes it. One whose state takes it and that does not fit is left out and reported, once while
     * it holds ({@see UnfitPluginReports}).
     *
     * @param  Capability  $capability  The capability.
     * @param  PluginWork  $work  What they are wanted for; new work unless the caller says otherwise.
     * @return list<InstalledPlugin>
     */
    public function ofCapability(Capability $capability, PluginWork $work = PluginWork::New): array
    {
        $handed = [];
        foreach ($this->installed() as $plugin) {
            if ($plugin->manifest->capability !== $capability || ! $work->allowedIn($plugin->state)) {
                continue;
            }
            if ($plugin->unfit !== null) {
                $this->unhanded($plugin);

                continue;
            }
            $handed[] = $plugin;
        }

        return $handed;
    }

    /**
     * A message transport, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginWork  $work  What it is wanted for; new work unless the caller says otherwise.
     * @return GuardedMessageTransportPlugin|Refusal A refusal with code `interfaceVersionMismatch` for one that
     *                                               does not fit, `unavailable` for one whose state does not
     *                                               take the work or that could not be made.
     */
    public function messageTransport(InstalledPlugin $plugin, PluginWork $work = PluginWork::New): GuardedMessageTransportPlugin|Refusal
    {
        $made = $this->make($plugin, Capability::MessageTransportInterface, $work);

        return $made instanceof MessageTransportInterface ? new GuardedMessageTransportPlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * An event publisher, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginWork  $work  What it is wanted for: a new listing is new work, changing or canceling a
     *                            listing it posted is work on what it has.
     * @return EventPublisherInterface|Refusal As {@see messageTransport()}.
     */
    public function eventPublisher(InstalledPlugin $plugin, PluginWork $work = PluginWork::New): EventPublisherInterface|Refusal
    {
        $made = $this->make($plugin, Capability::EventPublisherInterface, $work);

        return $made instanceof EventPublisherInterface ? new GuardedEventPublisherPlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * An import source, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginWork  $work  What it is wanted for; new work unless the caller says otherwise.
     * @return GuardedImportSourcePlugin|Refusal As {@see messageTransport()}.
     */
    public function importSource(InstalledPlugin $plugin, PluginWork $work = PluginWork::New): GuardedImportSourcePlugin|Refusal
    {
        $made = $this->make($plugin, Capability::ImportSourceInterface, $work);

        return $made instanceof ImportSourceInterface ? new GuardedImportSourcePlugin($this->guard, $plugin, $made, $this->environment, $this->faults, $this->siteSettings) : $this->refusalOf($made);
    }

    /**
     * A challenge plugin, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginWork  $work  What it is wanted for; new work unless the caller says otherwise.
     * @return ChallengeInterface|Refusal As {@see messageTransport()}.
     */
    public function challengePlugin(InstalledPlugin $plugin, PluginWork $work = PluginWork::New): ChallengeInterface|Refusal
    {
        $made = $this->make($plugin, Capability::ChallengeInterface, $work);

        return $made instanceof ChallengeInterface ? new GuardedChallengePlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * A backup destination, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginWork  $work  What it is wanted for; new work unless the caller says otherwise.
     * @return BackupDestinationInterface|Refusal As {@see messageTransport()}.
     */
    public function backupDestination(InstalledPlugin $plugin, PluginWork $work = PluginWork::New): BackupDestinationInterface|Refusal
    {
        $made = $this->make($plugin, Capability::BackupDestinationInterface, $work);

        return $made instanceof BackupDestinationInterface ? new GuardedBackupDestinationPlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * A storage plugin, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginWork  $work  What it is wanted for: a new file is new work, opening or removing a
     *                            file it keeps is a question about the past.
     * @return GuardedStoragePlugin|Refusal As {@see messageTransport()}.
     */
    public function storagePlugin(InstalledPlugin $plugin, PluginWork $work = PluginWork::New): GuardedStoragePlugin|Refusal
    {
        $made = $this->make($plugin, Capability::StorageInterface, $work);

        return $made instanceof StorageInterface ? new GuardedStoragePlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * A payment plugin, guarded: the one wrapper the core is handed, which also carries the calls of
     * every ability that adds some, each made only of a plugin that declares it. Its type is the
     * wrapper's, so the core reaches those calls after asking the plugin what it declares, and never by
     * the plugin's own class. A plugin that declares such an ability and does not implement its
     * PHP interface does not fit what it declares.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginWork  $work  What it is wanted for: a checkout and a newly saved method are new
     *                            work, a charge on a saved method ongoing, a refund or a read of a
     *                            charge the past.
     * @return GuardedPaymentPlugin|Refusal As {@see messageTransport()}: one that does not implement
     *                                      an ability it declares does not fit, and is refused with
     *                                      code `interfaceVersionMismatch`.
     */
    public function paymentPlugin(InstalledPlugin $plugin, PluginWork $work = PluginWork::New): GuardedPaymentPlugin|Refusal
    {
        $made = $this->make($plugin, Capability::PaymentInterface, $work);
        if (! $made instanceof PaymentInterface) {
            return $this->refusalOf($made);
        }

        return $this->guardedPayments($plugin, $made);
    }

    /**
     * The receiver of a plugin that receives calls, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return GuardedWebhookReceiver|Refusal A refusal with code `notFound` for one that receives no calls;
     *                                        otherwise as {@see messageTransport()}.
     */
    public function webhookReceiver(InstalledPlugin $plugin): GuardedWebhookReceiver|Refusal
    {
        if (! $plugin->receivesCalls()) {
            return new Refusal(RefusalCode::NotFound, 'That plugin receives no calls.', 'The plugin\'s manifest declares no webhook.');
        }
        $made = $this->make($plugin, null, PluginWork::Past);

        $words = $made instanceof PaymentInterface ? new PaymentPluginWords($this->faults, $plugin) : null;

        return $made instanceof WebhookReceiver ? new GuardedWebhookReceiver($this->guard, $plugin, $made, $words) : $this->refusalOf($made);
    }

    /**
     * Run a plugin's own test, in any state, guarded. It has a record by now: running its test is a
     * change an admin makes.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return SelfTestOutcome|Refusal A refusal with code `interfaceVersionMismatch` for one that does not
     *                                 fit; `unavailable` for a fault; `addressRefused` from the plugin.
     */
    public function selfTest(InstalledPlugin $plugin): SelfTestOutcome|Refusal
    {
        $made = $this->make($plugin, null, null);
        if (! $made instanceof PluginInterface) {
            return $this->refusalOf($made);
        }
        if ($made instanceof PaymentInterface) {
            return $this->guardedPayments($plugin, $made)->selfTest();
        }
        $capability = $plugin->manifest->capability->value;

        return $this->guard->call($plugin, $capability.'.selfTest', static fn (): SelfTestOutcome|Refusal => $made->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * What a plugin says of itself for its page, in any state, guarded (R575): nothing from one that does
     * not declare {@see PluginOwnAbility::ReportsFacts}, that has no record yet, or that does not fit. An
     * answer of more than {@see PluginFact::MOST_OWN} lines, or one that holds the value of a secret
     * setting, is nonsense: a fault, and no line of it is shown.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<PluginFact>|Refusal A refusal with code `unavailable` for a fault.
     */
    public function ownFacts(InstalledPlugin $plugin): array|Refusal
    {
        if (! $plugin->can(PluginOwnAbility::ReportsFacts) || $plugin->recordId === null || $plugin->fits() instanceof Refusal) {
            return [];
        }
        $made = $this->make($plugin, null, null);
        if ($made instanceof Refusal) {
            return $made;
        }
        if (! $made instanceof PluginFactReporter) {
            return [];
        }
        $secrets = $this->secretsOf($plugin);

        return $this->guard->call(
            $plugin,
            $plugin->manifest->capability->value.'.facts',
            static fn (): array => $made->facts(),
            static fn (mixed $answer): bool => is_array($answer) && self::factsAllowed($answer, $secrets),
        );
    }

    /**
     * Whether a plugin's answer about itself is one its contract allows: a short list of lines, none of
     * which holds a secret.
     *
     * @param  array<array-key, mixed>  $answer  What it answered.
     * @param  list<string>  $secrets  The values of its secret settings that are set.
     */
    private static function factsAllowed(array $answer, array $secrets): bool
    {
        if (! array_is_list($answer) || count($answer) > PluginFact::MOST_OWN) {
            return false;
        }
        foreach ($answer as $fact) {
            if (! $fact instanceof PluginFact) {
                return false;
            }
            foreach ($secrets as $secret) {
                if (str_contains($fact->label, $secret) || str_contains($fact->value, $secret)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A payment plugin in its guarded wrapper, the one way the core is handed one.
     *
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  PaymentInterface  $made  The plugin itself.
     */
    private function guardedPayments(InstalledPlugin $plugin, PaymentInterface $made): GuardedPaymentPlugin
    {
        return new GuardedPaymentPlugin($this->guard, $plugin, $made, $this->log, new PaymentPluginWords($this->faults, $plugin), $this->secretsOf($plugin));
    }

    /**
     * Make a plugin, inside the guard.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  ?Capability  $capability  The capability the core asks for; null when any will do.
     * @param  ?PluginWork  $work  What it is wanted for; null for its own test, in any state.
     *
     * @throws \LogicException When a plugin with no record would be made, which no caller does.
     */
    private function make(InstalledPlugin $plugin, ?Capability $capability, ?PluginWork $work): PluginInterface|Refusal
    {
        $fits = $plugin->fits();
        if ($fits instanceof Refusal) {
            if ($work !== null && $work->allowedIn($plugin->state)) {
                $this->unhanded($plugin);
            }

            return $fits;
        }
        if ($capability !== null && $plugin->manifest->capability !== $capability) {
            return new Refusal(RefusalCode::NotFound, 'That plugin does another type of work.', "The core asked for a {$capability->value}.");
        }
        if ($work !== null && ! $work->allowedIn($plugin->state)) {
            return $plugin->state === PluginState::Off
                ? new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin is off.", 'A plugin that is off is handed to nothing.')
                : new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin is closing down and takes on no new work.", "A plugin that is {$plugin->state->value} is not handed this work (INT-15).");
        }
        if ($plugin->recordId === null) {
            throw new \LogicException("The plugin {$plugin->name()} has no record, so it has never been changed and is off.");
        }
        $context = new PluginContext($plugin->name(), $this->settings->settingsOf($plugin), $this->stores->for($plugin->recordId), new OwnPluginCache($this->cache, $this->after, $plugin->recordId, $this->claims));
        /** @var class-string $class The manifest's class, which {@see InstalledPlugin::fits()} found. */
        $class = $plugin->manifest->class;
        $this->container->when(PluginFolders::classesOf($class))->needs(LoggerInterface::class)->give(fn (): PluginLog => $this->log->for($plugin->name()));
        // The container's HTTP client carries the event dispatcher, which makes any service from a class
        // name; a plugin's own is made with none.
        $this->container->when(PluginFolders::classesOf($class))->needs(Factory::class)->give(static fn (): Factory => new Factory);

        return $this->guard->call(
            $plugin,
            $plugin->manifest->capability->value.'.make',
            fn (): mixed => $this->container->make($plugin->manifest->class, ['context' => $context]),
            static fn (mixed $made): bool => $made instanceof PluginInterface,
        );
    }

    /**
     * The values of a plugin's secret settings that are set, which nothing it hands a payer's browser
     * may carry (SEC-4).
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<string>
     */
    private function secretsOf(InstalledPlugin $plugin): array
    {
        $settings = $this->settings->settingsOf($plugin);
        $secrets = [];
        foreach ($plugin->manifest->settings as $setting) {
            $value = $setting->secret ? $settings->text($setting->key) : null;
            if ($value !== null && $value !== '') {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }

    /**
     * Report that a plugin whose state takes work is handed to nothing because it does not fit: what an
     * admin enabled has stopped, and an admin should look (INT-12, SEC-25, OPS-6). It is one fault while
     * it holds, however often the plugin is looked for.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which does not fit.
     */
    private function unhanded(InstalledPlugin $plugin): void
    {
        $this->unfit->report($plugin);
    }

    /**
     * The refusal of a plugin that was not made as asked.
     *
     * @param  PluginInterface|Refusal  $made  What making it gave.
     */
    private function refusalOf(PluginInterface|Refusal $made): Refusal
    {
        return $made instanceof Refusal
            ? $made
            : new Refusal(RefusalCode::InterfaceVersionMismatch, 'That plugin cannot do what was asked of it.', 'The plugin\'s class does not implement the contract asked for.');
    }
}
