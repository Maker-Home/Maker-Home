<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginSettingType;
use App\Enums\Integrations\PluginState;
use App\Models\Integrations\PluginRecord;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\MissingPlugin;
use App\Support\Integrations\SettingPicks;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * What an admin changes about a plugin (docs/design.md ADM-4, INT-6, INT-12, INT-15, SEC-25): its
 * settings, its state and running its test. Each is made inside the operation's transaction, with the
 * admin as the actor, and the first of them makes the plugin's record, so installing a plugin is in
 * the audit trail. Enabling a plugin lets the work that waited for it go on
 * ({@see PluginResumption}). An update placed in its folder waits for nobody: the registry keeps it in
 * the audit trail by itself ({@see PluginRecords::keepManifest()}).
 *
 * Changes of state go one after another, under one named lock released with the transaction: each reads
 * what depends on the other plugins after the change before it has committed, so two admins disabling
 * the two transports that carry email at one moment cannot each see the other on. A change of
 * a plugin that has a record also holds that plugin's lock on storing calls, which the door takes
 * before it stores one ({@see storingCallsLock()}), so a call is never stored waiting for a plugin
 * that was switched off around it. It then locks the plugin's record for update before its checks, and
 * a write that starts to depend on the plugin reads that row under a shared lock first
 * ({@see PluginRecords::isOnForTransaction()}), so a refund, a charge, a stored file or a saved method
 * never comes to stand on a plugin switched off between the write's check and its commit.
 *
 * Each change is announced as `plugin.changed` in the same transaction (SEC-59, D127, NTF-5): the
 * plugin's id, its capability and state now, whether this change made its record (it was installed),
 * and whether a secret setting, its keys at the outside system, was given, changed or taken away. A
 * save or a state that writes nothing, compared by what the writers wrote, is announced only where it
 * made the record. The
 * board's notice reads that last fact. The hook names the fields that changed (`settings`, `state`), never
 * a value: a setting's value can be a secret, and the hook goes to outside subscribers too.
 */
final readonly class PluginAdministration
{
    /**
     * The lock every change of a plugin's state holds until its transaction ends, which a save of a
     * setting that names a plugin takes too, before its check ({@see PluginDependents::choosingSetting()}).
     */
    public const string STATE_LOCK = 'plugins.state';

    /** How long a change of state waits for another to commit, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  PluginRegistry  $registry  The installed plugins.
     * @param  PluginRecords  $records  Their records.
     * @param  PluginSettingValues  $settings  Their settings.
     * @param  PluginDependents  $dependents  What still depends on each.
     * @param  SettingAddressCheck  $addresses  Checks an address as it is saved.
     * @param  ChoiceMapEntryLists  $entryLists  The core's lists a map of picks is keyed by (INT-17).
     * @param  PluginResumption  $resumption  What goes on once a plugin is handed out again.
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  LoggerInterface  $log  The log.
     * @param  NamedLock  $locks  Puts changes of state one after another.
     */
    public function __construct(
        private PluginRegistry $registry,
        private PluginRecords $records,
        private PluginSettingValues $settings,
        private PluginDependents $dependents,
        private SettingAddressCheck $addresses,
        private ChoiceMapEntryLists $entryLists,
        private PluginResumption $resumption,
        private HookAnnouncer $hooks,
        private LoggerInterface $log,
        private NamedLock $locks,
    ) {}

    /**
     * The lock held while a call to a plugin is stored, and while the plugin's state changes.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     */
    public static function storingCallsLock(int $pluginRecordId): string
    {
        return 'plugins.storingCalls:'.$pluginRecordId;
    }

    /**
     * Give some of a plugin's settings new values; a null takes a value away.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  array<string, string|int|float|bool|array<array-key, mixed>|null>  $values  The values, by key; a pick or a map of picks as an object (INT-17).
     * @return InstalledPlugin|Refusal The plugin as it now is; a refusal with code `invalidArgument` for a
     *                                 key its manifest does not declare, a value of another type or shape, or
     *                                 its dev mode setting saved off on a development site, which
     *                                 forces it on,
     *                                 `addressRefused` for an address that may not be called,
     *                                 `unavailable` when another first change of it is being made.
     */
    public function changeSettings(InstalledPlugin $plugin, #[\SensitiveParameter] array $values): InstalledPlugin|Refusal
    {
        $problems = [];
        foreach ($values as $key => $value) {
            $setting = $plugin->manifest->setting($key);
            if ($setting === null) {
                $problems['settings.'.$key] = 'The plugin declares no such setting.';
            } elseif ($value !== null && ! $setting->type->accepts($value)) {
                $problems['settings.'.$key] = "This setting is of the type {$setting->type->value}.";
            } elseif (is_array($value) && $setting->type->picks()) {
                $kept = SettingPicks::kept($setting, $value, $setting->entries === null ? [] : array_map(strval(...), array_keys($this->entryLists->entries($setting->entries))));
                if (is_string($kept)) {
                    $problems['settings.'.$key] = $kept;
                } else {
                    $values[$key] = $kept === [] ? null : $kept;
                }
            } elseif ($value !== null && $plugin->devModeValue !== null && $key === $plugin->manifest->devModeSetting && $value !== $plugin->devModeValue) {
                // D278: a development site forces the dev mode on, and an admin does not switch it off there.
                $problems['settings.'.$key] = 'On this development site the plugin always uses its company\'s test account, so this stays on.';
            }
        }
        if ($problems !== []) {
            return StandardRefusals::invalidArgument($problems);
        }
        foreach ($values as $key => $value) {
            if (is_string($value) && $plugin->manifest->setting($key)?->type === PluginSettingType::Address) {
                $checked = $this->addresses->check($value, $key);
                if ($checked instanceof Refusal) {
                    return $checked;
                }
            }
        }
        $record = $this->records->ensure($plugin);
        if ($record instanceof Refusal) {
            return $record;
        }
        $written = $this->settings->change($record, $plugin->manifest, $values);
        $keysChanged = false;
        foreach ($written as $key) {
            $keysChanged = $keysChanged || $plugin->manifest->setting($key)?->secret === true;
        }
        if ($written !== [] || $record->wasRecentlyCreated) {
            $this->announce($record, $plugin->manifest->capability?->value, $written === [] ? [] : ['settings'], $keysChanged);
            $this->log->info('Plugin settings changed', ['plugin' => $plugin->name(), 'keys' => $written]);
        }

        return $plugin->withRecord($record->state, $record->id);
    }

    /**
     * Enable or disable a plugin (R213, INT-15). Enable asks that the plugin fits and that every setting
     * its manifest marks as needed is set, and lets what waited for it go on. Disable asks what still
     * depends on it, as {@see PluginDependents} says, and nothing of a plugin that does not fit, so an
     * admin always has a way out of a broken one. The same holds for every plugin alike, whatever its
     * manifest marks.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginState  $state  On or off.
     * @return InstalledPlugin|Refusal The plugin as it now is; a refusal with code
     *                                 `interfaceVersionMismatch` or `realSystemInDevelopment` for one
     *                                 that does not fit and is enabled, `settingsNeeded`, naming each,
     *                                 for one enabled while a setting its manifest marks as needed is
     *                                 unset or empty, `stillDependedOn` for one disabled while
     *                                 something depends on it, `unavailable` when another first change
     *                                 of it, or another change of state, is being made past the wait.
     */
    public function changeState(InstalledPlugin $plugin, PluginState $state): InstalledPlugin|Refusal
    {
        if (! $this->locks->acquireForTransaction(self::STATE_LOCK, self::LOCK_WAIT_SECONDS)
            || ($plugin->recordId !== null && ! $this->locks->acquireForTransaction(self::storingCallsLock($plugin->recordId), self::LOCK_WAIT_SECONDS))) {
            return new Refusal(RefusalCode::Unavailable, "Another change of a plugin's state is still being made. Try again shortly.", 'Another change of state held the lock past the wait.');
        }
        if ($plugin->recordId !== null) {
            // Before the checks: a write that holds the plugin on commits first, so its record is counted (INT-15).
            $this->records->lockForStateChange($plugin->recordId);
        }
        if ($state === PluginState::InUse) {
            $fits = $plugin->fits();
            if ($fits instanceof Refusal) {
                return $fits;
            }
            $unset = $this->neededUnset($plugin);
            if ($unset !== []) {
                return new Refusal(
                    RefusalCode::SettingsNeeded,
                    'Set '.implode(', ', $unset).' before the plugin is used.',
                    'The plugin\'s manifest marks settings as needed that are not set.',
                    array_fill_keys($unset, 'Needed before the plugin is used.'),
                );
            }
        }
        if ($state === PluginState::Off && $plugin->state === PluginState::InUse) {
            $free = $this->dependents->nothingDependsOn($plugin);
            if ($free instanceof Refusal) {
                return $free;
            }
        }
        $record = $this->records->ensure($plugin);
        if ($record instanceof Refusal) {
            return $record;
        }
        if ($this->records->changeState($record, $state, $plugin) || $record->wasRecentlyCreated) {
            $this->announce($record, $plugin->manifest->capability?->value, ['state'], false);
            $this->log->info('Plugin state changed', ['plugin' => $plugin->name(), 'state' => $state->value, 'version' => $plugin->manifest->version]);
        }
        $changed = $plugin->withRecord($record->state, $record->id);
        if ($state === PluginState::InUse) {
            $this->resumption->resume($changed);
        }

        return $changed;
    }

    /**
     * Disable a plugin that is on whose folder is gone, or whose manifest no longer reads (INT-15): its
     * record is switched off under the same locks as any change of state, and none of the plugin's code is
     * run, since there is none to run. Like a plugin that does not fit, it is handed to nothing, so nothing
     * is asked of what depends on it, and an admin always has a way to switch it off.
     *
     * @param  MissingPlugin  $plugin  The plugin, known by its record alone.
     * @return MissingPlugin|Refusal The plugin as it now is, off; a refusal with code `unavailable` when
     *                               another change of state is being made past the wait.
     */
    public function disableMissing(MissingPlugin $plugin): MissingPlugin|Refusal
    {
        if (! $this->locks->acquireForTransaction(self::STATE_LOCK, self::LOCK_WAIT_SECONDS)
            || ! $this->locks->acquireForTransaction(self::storingCallsLock($plugin->recordId), self::LOCK_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, "Another change of a plugin's state is still being made. Try again shortly.", 'Another change of state held the lock past the wait.');
        }
        $this->records->lockForStateChange($plugin->recordId);
        $record = PluginRecord::query()->findOrFail($plugin->recordId);
        $record->state = PluginState::Off;
        if ($record->isDirty()) {
            $record->save();
            $this->announce($record, null, ['state'], false);
            $this->log->info('Plugin state changed', ['plugin' => $plugin->name, 'state' => PluginState::Off->value, 'folder' => 'missing']);
        }

        return new MissingPlugin($plugin->name, $plugin->id, $record->state, $record->id);
    }

    /**
     * Run a plugin's own test, with its settings as saved. A plugin that does not fit, or that
     * throws, times out or answers nonsense, has not passed.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return SelfTestOutcome|Refusal A refusal with code `addressRefused` when an address in its settings
     *                                 may not be called, `unavailable` when another first change of it is
     *                                 being made.
     */
    public function test(InstalledPlugin $plugin): SelfTestOutcome|Refusal
    {
        $record = $this->records->ensure($plugin);
        if ($record instanceof Refusal) {
            return $record;
        }
        if ($record->wasRecentlyCreated) {
            $this->announce($record, $plugin->manifest->capability?->value, [], false);
        }
        $outcome = $this->registry->selfTest($plugin->withRecord($record->state, $record->id));
        if (! $outcome instanceof Refusal) {
            return $outcome;
        }

        return $outcome->code === RefusalCode::AddressRefused ? $outcome : new SelfTestOutcome(false, $outcome->message);
    }

    /**
     * The keys of the settings a plugin's manifest marks as needed that hold no value, or an empty text,
     * in the manifest's order.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<string>
     */
    private function neededUnset(InstalledPlugin $plugin): array
    {
        $unset = [];
        foreach ($this->settings->views($plugin) as $view) {
            if ($plugin->manifest->setting($view->key)?->needed === true && (! $view->isSet || (is_string($view->value) && trim($view->value) === ''))) {
                $unset[] = $view->key;
            }
        }

        return $unset;
    }

    /**
     * Tell of a plugin connected or disconnected by OAuth (INT-17): a change of its keys, told to the board
     * as a change of a secret setting is (D127). The caller is inside the operation's transaction.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which has a record.
     * @param  bool  $connected  Whether it was connected, rather than disconnected.
     */
    public function connectionChanged(InstalledPlugin $plugin, bool $connected): void
    {
        $record = $this->records->ensure($plugin);
        if ($record instanceof Refusal) {
            return;
        }
        $this->announce($record, $plugin->manifest->capability?->value, ['settings'], true);
        $this->log->info($connected ? 'Plugin connected' : 'Plugin disconnected', ['plugin' => $plugin->name()]);
    }

    /**
     * Announce a change of a plugin, in the caller's transaction.
     *
     * @param  PluginRecord  $record  Its record, as the change left it.
     * @param  ?string  $capability  The capability its manifest names; null for none, or for a plugin whose folder is gone.
     * @param  list<string>  $changedFields  The API's names of what changed: `settings`, `state`, or none
     *                                       when the change only made its record.
     * @param  bool  $keysChanged  Whether a secret setting was given, changed or taken away.
     */
    private function announce(PluginRecord $record, ?string $capability, array $changedFields, bool $keysChanged): void
    {
        $this->hooks->announce(HookName::PluginChanged, [
            'pluginId' => $record->public_id,
            'capability' => $capability,
            'state' => $record->state->value,
            'installed' => $record->wasRecentlyCreated,
            'keysChanged' => $keysChanged,
        ], $changedFields);
    }
}
