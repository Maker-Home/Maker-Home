<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MessageReplies;
use App\Contracts\Capabilities\MessageReplyHandlers;
use App\Contracts\Capabilities\MessageTransportInterface;
use App\Contracts\Capabilities\OAuthConnector;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginDetail;
use App\Contracts\Capabilities\PluginInterface;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\SelfTestResult;
use App\Contracts\Capabilities\SessionPublisherInterface;
use App\Contracts\Capabilities\SettingOptions;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EnvironmentName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\PluginState;
use App\Models\Integrations\PluginRecord;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Integrations\FoundPlugin;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Integrations\MissingPlugin;
use App\Support\Refusal;
use App\Support\Stubs\RuleCalls;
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
 * A plugin is on or off, and nothing else is its state (INT-15). The core is handed a plugin only when it
 * is on, only when it fits the contracts this server has, and only inside the guard for its contract,
 * which turns any failure into a recorded fault and a refusal. A plugin that is off is handed to nothing
 * and has no address for incoming calls. Which of several plugins that are on takes new work is its
 * area's setting or a record (INT-13), never the registry's to say. The plugin is made afresh for each
 * hand-out, by the container, with its context: its settings as saved, secrets decrypted, and its own
 * store; the log and Laravel's HTTP client it is given are its own, with no way to the container. Its own
 * test and what it says of itself can be asked in any state, so an admin can test it before enabling it.
 *
 * An update that changes a plugin's folder waits for nobody: the plugin is handed out as before, in its
 * state and with its settings. The first time the registry meets a manifest other
 * than the one the plugin's record keeps, the record keeps the new one, by the system, so the change is in
 * the audit trail once (SEC-25, {@see PluginRecords::keepManifest()}).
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
     * @param  SettingsReader  $siteSettings  The site's settings, which an import source's guard reads on each write of its roll, and
     *                                        the seconds one call may take, which each plugin made is told.
     * @param  RuleCalls  $ruleCalls  The one way a plugin's access rule is asked.
     * @param  NamedLock  $locks  The connection lock a plugin connected by OAuth is tested under (INT-17).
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
        private RuleCalls $ruleCalls,
        private NamedLock $locks,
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
            // D278: a development site forces the sandbox on; elsewhere it is an ordinary setting an admin switches.
            $devModeValue = $development && $found->unfit === null && $found->manifest->devModeSetting !== null ? true : null;
            $held = $development && $found->unfit === null && ! $readsOnly && $credentials === null && $devModeValue === null && ! PluginFolders::runsOnDevelopment($found);
            // OPS-6: a development site runs on fake plugins, so one that may reach an outside system is held back here.
            $heldReason = $held ? 'No dev mode available. This plugin\'s developer did not give it a mode for development sites, so it is not used on this one. On a real server it is used as its state says.' : null;
            $record = $records[$found->manifest->name] ?? null;
            if ($record === null) {
                $installed[] = new InstalledPlugin($found->manifest, $this->ids->forName($found->manifest->name), PluginState::Off, null, $heldReason ?? $found->unfit, $found->manifestHash, $held, $devModeValue, $readsOnly, $credentials);

                continue;
            }
            // A plugin an update changed is handed out as before, since every plugin ships with the server and is updated with it. Were
            // plugins ever to come from a marketplace and update by themselves, this is where such an update would wait for an admin; nothing does.
            if ($record->manifest_hash !== null && $record->manifest_hash !== $found->manifestHash) {
                $this->records->keepManifest($record, $found);
            }
            $installed[] = new InstalledPlugin($found->manifest, $record->publicId(), $record->state, $record->id, $heldReason ?? $found->unfit, $found->manifestHash, $held, $devModeValue, $readsOnly, $credentials);
        }

        return $installed;
    }

    /**
     * The plugin folders as this process read them, read again first where the records say what they
     * do not: a plugin an admin switched on whose folder was not read, or whose folder
     * was read with another manifest than the one its record keeps. So a long-running process, a worker
     * above all, that read the folders before an admin placed a plugin or switched it on, or before an
     * update placed in its folder was met in another process, goes by the folders as they are now, at its
     * next question, with no restart (INT-2). The folders are read again once for each change of the
     * records ({@see PluginFolders::readAgainFor()}): where they still disagree, the plugin is missing, or
     * its manifest changed, as {@see missing()} and {@see installed()} say, and they are not read again for
     * it until a record changes.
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
            $disagree = $disagree || ($record->state === PluginState::InUse && (! isset($read[$name]) || ($record->manifest_hash !== null && $record->manifest_hash !== $read[$name])));
        }
        if (! $disagree) {
            return $found;
        }
        sort($said, SORT_STRING);
        $this->folders->readAgainFor(implode("\n", $said));

        return $this->folders->found();
    }

    /**
     * Each plugin an admin switched on whose folder is not found, because an update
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
            if (isset($found[$name]) || $record->state !== PluginState::InUse) {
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
     * The plugins of a capability the core may be handed now: those that are on and fit. One that is on
     * and does not fit is left out and reported, once while it holds ({@see UnfitPluginReports}).
     *
     * @param  Capability  $capability  The capability.
     * @return list<InstalledPlugin>
     */
    public function ofCapability(Capability $capability): array
    {
        $handed = [];
        foreach ($this->installed() as $plugin) {
            if ($plugin->manifest->capability !== $capability || $plugin->state !== PluginState::InUse) {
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
     * Every access rule the core asks now, guarded (INT-10, INT-15): the rule of each plugin that is on and
     * declares {@see PluginOwnAbility::AddsAccessRule}, whatever its capability, in the order of the plugins'
     * names. A rule that fails counts as a denial, so none is left out: the plugin is made at each check,
     * inside it, and one that cannot be made, or that does not fit, answers that it failed. One that is on
     * and does not fit is reported too, once while it holds. A plugin that is off hands out nothing.
     *
     * @return list<GuardedAccessRule>
     */
    public function accessRules(): array
    {
        $rules = [];
        foreach ($this->installed() as $plugin) {
            if (! $plugin->can(PluginOwnAbility::AddsAccessRule) || $plugin->state !== PluginState::InUse) {
                continue;
            }
            if ($plugin->unfit !== null) {
                $this->unhanded($plugin);
            }
            $rules[] = new GuardedAccessRule($this->ruleCalls, $plugin, function (\Closure $within, \Closure $faulted) use ($plugin): AccessRule|Refusal {
                $made = $this->make($plugin, null, true, $within, $faulted);

                return $made instanceof AccessRule ? $made : $this->refusalOf($made);
            });
        }

        return $rules;
    }

    /**
     * A message transport, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return GuardedMessageTransportPlugin|Refusal A refusal with code `interfaceVersionMismatch` for one that
     *                                               does not fit, `unavailable` for one that is off or that
     *                                               could not be made.
     */
    public function messageTransport(InstalledPlugin $plugin): GuardedMessageTransportPlugin|Refusal
    {
        $made = $this->make($plugin, Capability::MessageTransportInterface, true);

        return $made instanceof MessageTransportInterface ? new GuardedMessageTransportPlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * A session publisher, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return SessionPublisherInterface|Refusal As {@see messageTransport()}.
     */
    public function sessionPublisher(InstalledPlugin $plugin): SessionPublisherInterface|Refusal
    {
        $made = $this->make($plugin, Capability::SessionPublisherInterface, true);

        return $made instanceof SessionPublisherInterface ? new GuardedSessionPublisherPlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * An import source, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return GuardedImportSourcePlugin|Refusal As {@see messageTransport()}.
     */
    public function importSource(InstalledPlugin $plugin): GuardedImportSourcePlugin|Refusal
    {
        $made = $this->make($plugin, Capability::ImportSourceInterface, true);

        return $made instanceof ImportSourceInterface ? new GuardedImportSourcePlugin($this->guard, $plugin, $made, $this->environment, $this->faults, $this->siteSettings) : $this->refusalOf($made);
    }

    /**
     * A challenge plugin, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return ChallengeInterface|Refusal As {@see messageTransport()}.
     */
    public function challengePlugin(InstalledPlugin $plugin): ChallengeInterface|Refusal
    {
        $made = $this->make($plugin, Capability::ChallengeInterface, true);

        return $made instanceof ChallengeInterface ? new GuardedChallengePlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * A backup destination, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return BackupDestinationInterface|Refusal As {@see messageTransport()}.
     */
    public function backupDestination(InstalledPlugin $plugin): BackupDestinationInterface|Refusal
    {
        $made = $this->make($plugin, Capability::BackupDestinationInterface, true);

        return $made instanceof BackupDestinationInterface ? new GuardedBackupDestinationPlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * A storage plugin, guarded.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return GuardedStoragePlugin|Refusal As {@see messageTransport()}.
     */
    public function storagePlugin(InstalledPlugin $plugin): GuardedStoragePlugin|Refusal
    {
        $made = $this->make($plugin, Capability::StorageInterface, true);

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
     * @return GuardedPaymentPlugin|Refusal As {@see messageTransport()}: one that does not implement
     *                                      an ability it declares does not fit, and is refused with
     *                                      code `interfaceVersionMismatch`.
     */
    public function paymentPlugin(InstalledPlugin $plugin): GuardedPaymentPlugin|Refusal
    {
        $made = $this->make($plugin, Capability::PaymentInterface, true);
        if (! $made instanceof PaymentInterface) {
            return $this->refusalOf($made);
        }

        return $this->guardedPayments($plugin, $made);
    }

    /**
     * The receiver of a plugin that receives calls, guarded: only of one that is on, since one that is
     * off has no address for incoming calls (INT-15).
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
        $made = $this->make($plugin, null, true);

        $words = $made instanceof PaymentInterface ? new PaymentPluginWords($this->faults, $plugin) : null;

        return $made instanceof WebhookReceiver ? new GuardedWebhookReceiver($this->guard, $plugin, $made, $words) : $this->refusalOf($made);
    }

    /**
     * Run a plugin's own test, in any state, guarded. It has a record by now: running its test is a
     * change an admin makes.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return SelfTestResult|Refusal A refusal with code `interfaceVersionMismatch` for one that does not
     *                                fit; `unavailable` for a fault; `addressRefused` from the plugin.
     */
    public function selfTest(InstalledPlugin $plugin): SelfTestResult|Refusal
    {
        $made = $this->make($plugin, null, false);
        if (! $made instanceof PluginInterface) {
            return $this->refusalOf($made);
        }
        if ($made instanceof PaymentInterface) {
            return $this->guardedPayments($plugin, $made)->selfTest();
        }

        $test = fn (): SelfTestResult|Refusal => $this->guard->call($plugin, $plugin->manifest->actionPrefix().'.selfTest', static fn (): SelfTestResult|Refusal => $made->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestResult);
        if (! $plugin->can(PluginOwnAbility::ConnectsWithOAuth) || $plugin->recordId === null) {
            return $test();
        }
        // A test may renew the plugin's tokens, so it runs under the lock every renewal holds (INT-17).
        $lock = PluginConnections::lockName($plugin->recordId);
        if (! $this->locks->acquireForSession($lock, 30.0)) {
            return new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin is busy renewing its connection. Try again shortly.", 'Another call held the plugin\'s connection lock past the wait.');
        }
        try {
            return $test();
        } finally {
            $this->locks->releaseForSession($lock);
        }
    }

    /**
     * What a plugin says of itself for its page, in any state, guarded (R575): nothing from one that does
     * not declare {@see PluginOwnAbility::ReportsStatus}, that has no record yet, or that does not fit. An
     * answer of more than {@see PluginDetail::MOST_OWN} lines, or one that holds the value of a secret
     * setting, is nonsense: a fault, and no line of it is shown.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<PluginDetail>|Refusal A refusal with code `unavailable` for a fault.
     */
    public function getOwnDetails(InstalledPlugin $plugin): array|Refusal
    {
        if (! $plugin->can(PluginOwnAbility::ReportsStatus) || $plugin->recordId === null || $plugin->fits() instanceof Refusal) {
            return [];
        }
        $made = $this->make($plugin, null, false);
        if ($made instanceof Refusal) {
            return $made;
        }
        if (! $made instanceof PluginStatus) {
            return [];
        }
        $secrets = $this->secretsOf($plugin);

        return $this->guard->call(
            $plugin,
            $plugin->manifest->actionPrefix().'.details',
            static fn (): array => $made->details(),
            static fn (mixed $answer): bool => is_array($answer) && self::hasAllowedDetails($answer, $secrets),
        );
    }

    /**
     * An accounting exporter (PAY-15), as {@see messageTransport()} hands out a transport: only while it is on
     * and fits, in its guard.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return GuardedAccountingExporterPlugin|Refusal As {@see messageTransport()}.
     */
    public function accountingExporter(InstalledPlugin $plugin): GuardedAccountingExporterPlugin|Refusal
    {
        $made = $this->make($plugin, Capability::AccountingExporterInterface, true);

        return $made instanceof AccountingExporterInterface ? new GuardedAccountingExporterPlugin($this->guard, $plugin, $made) : $this->refusalOf($made);
    }

    /**
     * A plugin's OAuth connection (INT-17), in any state, guarded: one that declares
     * {@see PluginOwnAbility::ConnectsWithOAuth}, has a record and fits. The caller holds the plugin's
     * connection lock ({@see PluginConnections}).
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return GuardedOAuthConnector|Refusal A refusal with code `notFound` for one that does not connect so,
     *                                       `unavailable` when it cannot be made.
     */
    public function oauthConnector(InstalledPlugin $plugin): GuardedOAuthConnector|Refusal
    {
        if (! $plugin->can(PluginOwnAbility::ConnectsWithOAuth) || $plugin->recordId === null) {
            return new Refusal(RefusalCode::NotFound, 'This plugin is not connected by signing in at its company.', 'The plugin does not declare connectsWithOAuth, or has no record yet.');
        }
        $fits = $plugin->fits();
        if ($fits instanceof Refusal) {
            return $fits;
        }
        $made = $this->make($plugin, null, false);
        if ($made instanceof Refusal) {
            return $made;
        }

        return $made instanceof OAuthConnector ? new GuardedOAuthConnector($this->guard, $plugin, $made) : new Refusal(RefusalCode::Unavailable, 'The plugin cannot be connected now.', 'The plugin declares connectsWithOAuth and its class does not implement OAuthConnector.');
    }

    /**
     * A plugin's lists of choices for its settings (INT-17), in any state, guarded: one whose class
     * implements {@see SettingOptions}, has a record and fits.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return GuardedSettingOptions|Refusal A refusal with code `notFound` for one with no record or no lists,
     *                                       `unavailable` when it cannot be made.
     */
    public function settingOptions(InstalledPlugin $plugin): GuardedSettingOptions|Refusal
    {
        if ($plugin->recordId === null) {
            return new Refusal(RefusalCode::NotFound, 'Save the plugin\'s settings before picking from its lists.', 'The plugin has no record yet.');
        }
        $fits = $plugin->fits();
        if ($fits instanceof Refusal) {
            return $fits;
        }
        $made = $this->make($plugin, null, false);
        if ($made instanceof Refusal) {
            return $made;
        }

        return $made instanceof SettingOptions ? new GuardedSettingOptions($this->guard, $plugin, $made) : new Refusal(RefusalCode::NotFound, 'This plugin has no lists to pick from.', 'The plugin\'s class does not implement SettingOptions.');
    }

    /**
     * The problems with its settings a plugin reports for its page, in any state, guarded as its facts are
     * (INT-6): none from one that does not declare {@see PluginOwnAbility::ReportsStatus}, that has no
     * record yet, or that does not fit. An answer of more than {@see PluginProblem::MOST}, or one that
     * holds the value of a secret setting, is nonsense: a fault, and none of it is shown.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<PluginProblem>|Refusal A refusal with code `unavailable` for a fault.
     */
    public function ownProblems(InstalledPlugin $plugin): array|Refusal
    {
        if (! $plugin->can(PluginOwnAbility::ReportsStatus) || $plugin->recordId === null || $plugin->fits() instanceof Refusal) {
            return [];
        }
        $made = $this->make($plugin, null, false);
        if ($made instanceof Refusal) {
            return $made;
        }
        if (! $made instanceof PluginStatus) {
            return [];
        }
        $secrets = $this->secretsOf($plugin);

        return $this->guard->call(
            $plugin,
            $plugin->manifest->actionPrefix().'.problems',
            static fn (): array => $made->problems(),
            static fn (mixed $answer): bool => is_array($answer) && self::problemsAllowed($answer, $secrets),
        );
    }

    /**
     * Whether a plugin's problems are an answer its contract allows: a short list, none of which holds a
     * secret.
     *
     * @param  array<array-key, mixed>  $answer  What it answered.
     * @param  list<string>  $secrets  The values of its secret settings that are set.
     */
    private static function problemsAllowed(array $answer, array $secrets): bool
    {
        if (! array_is_list($answer) || count($answer) > PluginProblem::MOST) {
            return false;
        }
        foreach ($answer as $problem) {
            if (! $problem instanceof PluginProblem) {
                return false;
            }
            foreach ($secrets as $secret) {
                if (str_contains($problem->title, $secret) || str_contains($problem->detail, $secret)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether a plugin's answer about itself is one its contract allows: a short list of lines, none of
     * which holds a secret.
     *
     * @param  array<array-key, mixed>  $answer  What it answered.
     * @param  list<string>  $secrets  The values of its secret settings that are set.
     */
    private static function hasAllowedDetails(array $answer, array $secrets): bool
    {
        if (! array_is_list($answer) || count($answer) > PluginDetail::MOST_OWN) {
            return false;
        }
        foreach ($answer as $fact) {
            if (! $fact instanceof PluginDetail) {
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
     * @param  bool  $handed  Whether the core is handed it for work, which only a plugin that is on is;
     *                        false for its own test and what it says of itself, in any state.
     * @param  ?\Closure(\Closure(): mixed): mixed  $within  What the making is run inside, as an access rule's call asks; null for nothing.
     * @param  ?\Closure(string): void  $faulted  Told the id of the fault where making it faulted.
     *
     * @throws \LogicException When a plugin with no record would be made, which no caller does.
     */
    private function make(InstalledPlugin $plugin, ?Capability $capability, bool $handed, ?\Closure $within = null, ?\Closure $faulted = null): PluginInterface|Refusal
    {
        $fits = $plugin->fits();
        if ($fits instanceof Refusal) {
            if ($handed && $plugin->state === PluginState::InUse) {
                $this->unhanded($plugin);
            }

            return $fits;
        }
        if ($capability !== null && $plugin->manifest->capability !== $capability) {
            return new Refusal(RefusalCode::NotFound, 'That plugin does another type of work.', "The core asked for a {$capability->value}.");
        }
        if ($handed && $plugin->state !== PluginState::InUse) {
            return new Refusal(RefusalCode::Unavailable, "The {$plugin->name()} plugin is off.", 'A plugin that is off is handed to nothing.');
        }
        if ($plugin->recordId === null) {
            throw new \LogicException("The plugin {$plugin->name()} has no record, so it has never been changed and is off.");
        }
        $context = new PluginContext($plugin->name(), $this->settings->settingsOf($plugin), $this->stores->for($plugin->recordId), new OwnPluginCache($this->cache, $this->after, $plugin->recordId, $this->claims), max(1, $this->siteSettings->integer(IntegrationSettings::CALL_SECONDS)));
        /** @var class-string $class The manifest's class, which {@see InstalledPlugin::fits()} found. */
        $class = $plugin->manifest->class;
        $this->container->when(PluginFolders::classesOf($class))->needs(LoggerInterface::class)->give(fn (): PluginLog => $this->log->for($plugin->name()));
        // The container's HTTP client carries the event dispatcher, which makes any service from a class
        // name; a plugin's own is made with none.
        $this->container->when(PluginFolders::classesOf($class))->needs(Factory::class)->give(static fn (): Factory => new Factory);
        // A transport's handler of replies finds only the messages that transport carried (EVT-46).
        $recordId = $plugin->recordId;
        $this->container->when(PluginFolders::classesOf($class))->needs(MessageReplies::class)->give(fn (): MessageReplies => $this->container->make(MessageReplyHandlers::class)->getForPlugin($recordId));

        $making = fn (): mixed => $this->container->make($plugin->manifest->class, ['context' => $context]);

        return $this->guard->call(
            $plugin,
            $plugin->manifest->actionPrefix().'.make',
            $within === null ? $making : static fn (): mixed => $within($making),
            static fn (mixed $made): bool => $made instanceof PluginInterface,
            IntegrationSettings::CALL_SECONDS,
            false,
            $faulted,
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
     * Report that a plugin that is on is handed to nothing because it does not fit: what an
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
