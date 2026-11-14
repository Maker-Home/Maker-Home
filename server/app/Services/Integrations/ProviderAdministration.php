<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderSettingType;
use App\Enums\Integrations\ProviderState;
use App\Models\Integrations\ProviderRecord;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * What an admin changes about a provider (docs/design.md ADM-4, INT-6, INT-12, INT-15, SEC-25): its
 * settings, its state and running its test. Each is made inside the operation's transaction, with the
 * admin as the actor, and the first of them makes the provider's record, so installing a provider is in
 * the audit trail. Giving a provider a state it is handed in accepts its folder as it is (SEC-25), so an
 * update placed in its folder is used only once an admin has done so, and lets the work that waited for
 * it go on ({@see ProviderResumption}).
 *
 * Changes of state go one after another, under one named lock released with the transaction: each reads
 * what depends on the other providers after the change before it has committed, so two admins winding
 * down the two transports that carry email at one moment cannot each see the other in use. A change of
 * a provider that has a record also holds that provider's lock on storing calls, which the door takes
 * before it stores one ({@see storingCallsLock()}), so a call is never stored waiting for a provider
 * that was switched off around it.
 *
 * Each change is announced as `provider.changed` in the same transaction (SEC-59, D127, NTF-5): the
 * provider's id, its capability and state now, whether this change made its record (it was installed),
 * and whether a secret setting, its keys at the outside system, was given, changed or taken away. A
 * save or a state that writes nothing, compared by what the writers wrote, is announced only where it
 * made the record. The
 * board's notice reads that last fact. The hook names the fields that changed (`settings`, `state`), never
 * a value: a setting's value can be a secret, and the hook goes to outside subscribers too.
 */
final readonly class ProviderAdministration
{
    /** The lock every change of a provider's state holds until its transaction ends. */
    private const string STATE_LOCK = 'providers.state';

    /** How long a change of state waits for another to commit, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ProviderRegistry  $registry  The installed providers.
     * @param  ProviderRecords  $records  Their records.
     * @param  ProviderSettingValues  $settings  Their settings.
     * @param  ProviderDependents  $dependents  What still depends on each.
     * @param  SettingAddressCheck  $addresses  Checks an address as it is saved.
     * @param  ProviderResumption  $resumption  What goes on once a provider is handed out again.
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  LoggerInterface  $log  The log.
     * @param  NamedLock  $locks  Puts changes of state one after another.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private ProviderRecords $records,
        private ProviderSettingValues $settings,
        private ProviderDependents $dependents,
        private SettingAddressCheck $addresses,
        private ProviderResumption $resumption,
        private HookAnnouncer $hooks,
        private LoggerInterface $log,
        private NamedLock $locks,
    ) {}

    /**
     * The lock held while a call to a provider is stored, and while the provider's state changes.
     *
     * @param  int  $providerRecordId  The provider's record.
     */
    public static function storingCallsLock(int $providerRecordId): string
    {
        return 'providers.storingCalls:'.$providerRecordId;
    }

    /**
     * Give some of a provider's settings new values; a null takes a value away.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  array<string, string|int|float|bool|null>  $values  The values, by key.
     * @return InstalledProvider|Refusal The provider as it now is; a refusal with code `malformed` for a
     *                                   key its manifest does not declare or a value of another type,
     *                                   `addressRefused` for an address that may not be called,
     *                                   `unavailable` when another first change of it is being made.
     */
    public function changeSettings(InstalledProvider $provider, #[\SensitiveParameter] array $values): InstalledProvider|Refusal
    {
        $problems = [];
        foreach ($values as $key => $value) {
            $setting = $provider->manifest->setting($key);
            if ($setting === null) {
                $problems['settings.'.$key] = 'The provider declares no such setting.';
            } elseif ($value !== null && ! $setting->type->accepts($value)) {
                $problems['settings.'.$key] = "This setting is of the type {$setting->type->value}.";
            }
        }
        if ($problems !== []) {
            return StandardRefusals::malformed($problems);
        }
        foreach ($values as $key => $value) {
            if (is_string($value) && $provider->manifest->setting($key)?->type === ProviderSettingType::Address) {
                $checked = $this->addresses->check($value, $key);
                if ($checked instanceof Refusal) {
                    return $checked;
                }
            }
        }
        $record = $this->records->ensure($provider);
        if ($record instanceof Refusal) {
            return $record;
        }
        $written = $this->settings->change($record, $provider->manifest, $values);
        $keysChanged = false;
        foreach ($written as $key) {
            $keysChanged = $keysChanged || $provider->manifest->setting($key)?->secret === true;
        }
        if ($written !== [] || $record->wasRecentlyCreated) {
            $this->announce($record, $provider, $written === [] ? [] : ['settings'], $keysChanged);
            $this->log->info('Provider settings changed', ['provider' => $provider->name(), 'keys' => $written]);
        }

        return $provider->withRecord($record->state, $record->id);
    }

    /**
     * Give a provider a state (R213). Whether it fits is asked only of in use, the one state that takes on
     * new work: a provider that does not fit is handed to nothing in any state, so it may always be wound
     * down and switched off. What would be left without it is asked as {@see ProviderDependents} says.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderState  $state  The state.
     * @return InstalledProvider|Refusal The provider as it now is; a refusal with code
     *                                   `interfaceVersionMismatch` or `realSystemInDevelopment` for one
     *                                   that does not fit and is given in use, `stillDependedOn` for one
     *                                   given a state that takes on no new work while something depends on
     *                                   it, `unavailable` when another first change of it, or another
     *                                   change of state, is being made past the wait.
     */
    public function changeState(InstalledProvider $provider, ProviderState $state): InstalledProvider|Refusal
    {
        if (! $this->locks->takeForTransaction(self::STATE_LOCK, self::LOCK_WAIT_SECONDS)
            || ($provider->recordId !== null && ! $this->locks->takeForTransaction(self::storingCallsLock($provider->recordId), self::LOCK_WAIT_SECONDS))) {
            return new Refusal(RefusalCode::Unavailable, "Another change of a provider's state is still being made. Try again shortly.", 'Another change of state held the lock past the wait.');
        }
        if ($state->takesOnNew()) {
            $fits = $provider->fits();
            if ($fits instanceof Refusal && ! $provider->updateWaiting) {
                return $fits;
            }
        }
        $free = $this->dependents->nothingDependsOn($provider, $state);
        if ($free instanceof Refusal) {
            return $free;
        }
        $record = $this->records->ensure($provider);
        if ($record instanceof Refusal) {
            return $record;
        }
        if ($this->records->changeState($record, $state, $provider) || $record->wasRecentlyCreated) {
            $this->announce($record, $provider, ['state'], false);
            $this->log->info('Provider state changed', ['provider' => $provider->name(), 'state' => $state->value, 'version' => $provider->manifest->version]);
        }
        $changed = $provider->withRecord($record->state, $record->id, $state->isHanded());
        if ($state->isHanded()) {
            $this->resumption->resume($changed);
        }

        return $changed;
    }

    /**
     * Run a provider's own test, with its settings as saved. A provider that does not fit, or that
     * throws, times out or answers nonsense, has not passed.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return SelfTestOutcome|Refusal A refusal with code `addressRefused` when an address in its settings
     *                                 may not be called, `unavailable` when another first change of it is
     *                                 being made.
     */
    public function test(InstalledProvider $provider): SelfTestOutcome|Refusal
    {
        $record = $this->records->ensure($provider);
        if ($record instanceof Refusal) {
            return $record;
        }
        if ($record->wasRecentlyCreated) {
            $this->announce($record, $provider, [], false);
        }
        $outcome = $this->registry->selfTest($provider->withRecord($record->state, $record->id));
        if (! $outcome instanceof Refusal) {
            return $outcome;
        }

        return $outcome->code === RefusalCode::AddressRefused ? $outcome : new SelfTestOutcome(false, $outcome->message);
    }

    /**
     * Announce a change of a provider, in the caller's transaction.
     *
     * @param  ProviderRecord  $record  Its record, as the change left it.
     * @param  InstalledProvider  $provider  The provider.
     * @param  list<string>  $changedFields  The API's names of what changed: `settings`, `state`, or none
     *                                       when the change only made its record.
     * @param  bool  $keysChanged  Whether a secret setting was given, changed or taken away.
     */
    private function announce(ProviderRecord $record, InstalledProvider $provider, array $changedFields, bool $keysChanged): void
    {
        $this->hooks->announce(HookName::ProviderChanged, [
            'providerId' => $record->public_id,
            'capability' => $provider->manifest->capability->value,
            'state' => $record->state->value,
            'installed' => $record->wasRecentlyCreated,
            'keysChanged' => $keysChanged,
        ], $changedFields);
    }
}
