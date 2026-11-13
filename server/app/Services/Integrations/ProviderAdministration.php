<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderSettingType;
use App\Enums\Integrations\ProviderState;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * What an admin changes about a provider (docs/design.md ADM-4, INT-6, INT-12, INT-15, SEC-25): its
 * settings, its state and running its test. Each is made inside the operation's transaction, with the
 * admin as the actor, and the first of them makes the provider's record, so installing a provider is in
 * the audit trail.
 */
final readonly class ProviderAdministration
{
    /**
     * @param  ProviderRegistry  $registry  The installed providers.
     * @param  ProviderRecords  $records  Their records.
     * @param  ProviderSettingValues  $settings  Their settings.
     * @param  ProviderDependents  $dependents  What still depends on each.
     * @param  SettingAddressCheck  $addresses  Checks an address as it is saved.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private ProviderRecords $records,
        private ProviderSettingValues $settings,
        private ProviderDependents $dependents,
        private SettingAddressCheck $addresses,
        private LoggerInterface $log,
    ) {}

    /**
     * Give some of a provider's settings new values; a null takes a value away.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  array<string, string|int|float|bool|null>  $values  The values, by key.
     * @return InstalledProvider|Refusal The provider as it now is; a refusal with code `malformed` for a
     *                                   key its manifest does not declare or a value of another type,
     *                                   `addressRefused` for an address that may not be called.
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
        $this->settings->change($record, $provider->manifest, $values);
        $this->log->info('Provider settings changed', ['provider' => $provider->name(), 'keys' => array_keys($values)]);

        return $provider->withRecord($record->state, $record->id);
    }

    /**
     * Give a provider a state.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderState  $state  The state.
     * @return InstalledProvider|Refusal The provider as it now is; a refusal with code
     *                                   `interfaceVersionMismatch` for one that does not fit and is not
     *                                   being switched off, `stillDependedOn` for one switched off while
     *                                   something depends on it.
     */
    public function changeState(InstalledProvider $provider, ProviderState $state): InstalledProvider|Refusal
    {
        if ($state !== ProviderState::Off) {
            $fits = $provider->fits();
            if ($fits instanceof Refusal) {
                return $fits;
            }
        } elseif ($provider->state !== ProviderState::Off) {
            $free = $this->dependents->nothingDependsOn($provider);
            if ($free instanceof Refusal) {
                return $free;
            }
        }
        $record = $this->records->ensure($provider);
        $this->records->changeState($record, $state);
        $this->log->info('Provider state changed', ['provider' => $provider->name(), 'state' => $state->value]);

        return $provider->withRecord($record->state, $record->id);
    }

    /**
     * Run a provider's own test, with its settings as saved. A provider that does not fit, or that
     * throws, times out or answers nonsense, has not passed.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return SelfTestOutcome|Refusal A refusal with code `addressRefused` when an address in its settings
     *                                 may not be called.
     */
    public function test(InstalledProvider $provider): SelfTestOutcome|Refusal
    {
        $record = $this->records->ensure($provider);
        $outcome = $this->registry->selfTest($provider->withRecord($record->state, $record->id));
        if (! $outcome instanceof Refusal) {
            return $outcome;
        }

        return $outcome->code === RefusalCode::AddressRefused ? $outcome : new SelfTestOutcome(false, $outcome->message);
    }
}
