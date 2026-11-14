<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\ProviderAbility;
use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ProviderSettingType;
use App\Enums\Integrations\WebhookReceiverAbility;

/**
 * A provider's manifest, `manifest.json` in its folder (docs/design.md INT-2, INT-4, INT-6, INT-9,
 * INT-12): what the provider is and needs, as data the core reads without running the provider.
 *
 *     {
 *       "name": "<the folder's name>",
 *       "version": "<the provider's own version>",
 *       "capability": "messageTransport",
 *       "contractVersion": "1",
 *       "class": "Providers\\<Name>\\<Class>",
 *       "abilities": ["carriesEmail"],
 *       "settings": [{"key": "apiKey", "type": "text", "secret": true, "description": "..."}],
 *       "leastAuthority": "A key that can only send.",
 *       "services": ["Psr\\Clock\\ClockInterface"],
 *       "webhook": {"contractVersion": "1", "headers": ["x-event-kind"]},
 *       "listensTo": [],
 *       "local": false
 *     }
 *
 * `webhook` is null or left out for a provider that receives no calls, and its `headers` name the headers
 * the provider needs of a call after the door, which are kept with the stored call; `abilities` may hold
 * those of its capability and, for one that receives calls, those of the webhook receiver. `services`
 * names each core service the provider's classes take besides their context (SEC-25, INT-6): the
 * registry compares it with what their constructors ask for and with the services a provider may take
 * at all. `local`, false when it is left out, says the provider reaches nothing beyond this machine
 * whatever library it uses, so it may run on a developer's machine (OPS-6); review checks the claim, and
 * the registry still holds one that names a way out. Reading refuses a manifest whose fields are missing or of the wrong kind, whose name is not its
 * folder's, whose capability, ability, setting type or hook is not one there is, or whose settings repeat
 * a key; one with a secret setting that states no least authority (INT-6); one that keeps a header that
 * carries a credential; and one that listens to hooks, since nothing yet hands a hook to a provider.
 * Whether its versions, its class and its services fit is a separate question the registry asks, so a
 * provider built for another version is listed and refused, never hidden.
 */
final readonly class ProviderManifest
{
    /** The headers a manifest may never keep, since each carries a credential of its own. */
    private const array CREDENTIAL_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'mh-integration-key'];

    /**
     * @param  string  $name  The provider's name, which is its folder's.
     * @param  string  $version  Its own version.
     * @param  Capability  $capability  The capability it implements.
     * @param  string  $contractVersion  The version of that capability's contract it was built for.
     * @param  string  $class  Its class, which implements the contract.
     * @param  list<ProviderAbility>  $abilities  The optional abilities it declares.
     * @param  list<ManifestSetting>  $settings  The settings and secrets it needs.
     * @param  ?string  $leastAuthority  The least authority its key needs at the outside system.
     * @param  ?string  $webhookContractVersion  The webhook receiver contract's version it was built for;
     *                                           null when it receives no calls.
     * @param  list<HookName>  $listensTo  The hooks it listens to.
     * @param  list<string>  $services  The core services its classes take besides their context, by class or interface name.
     * @param  list<string>  $webhookHeaders  The headers of a call it needs after the door, by lower-case name.
     * @param  bool  $local  Whether it declares that it reaches nothing beyond this machine.
     */
    public function __construct(
        public string $name,
        public string $version,
        public Capability $capability,
        public string $contractVersion,
        public string $class,
        public array $abilities,
        public array $settings,
        public ?string $leastAuthority,
        public ?string $webhookContractVersion,
        public array $listensTo,
        public array $services = [],
        public array $webhookHeaders = [],
        public bool $local = false,
    ) {}

    /**
     * Read a manifest from its JSON text.
     *
     * @param  string  $json  The text of `manifest.json`.
     * @param  string  $folder  The name of the folder it is in.
     *
     * @throws ManifestRefused When it is not a manifest this registry can read.
     */
    public static function read(string $json, string $folder): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ManifestRefused("The manifest of {$folder} is not JSON.");
        }
        if (! is_array($data)) {
            throw new ManifestRefused("The manifest of {$folder} is not a JSON object.");
        }
        $name = self::text($data, 'name', $folder);
        if ($name !== $folder) {
            throw new ManifestRefused("The manifest of {$folder} names another provider, {$name}.");
        }
        $capability = Capability::tryFrom(self::text($data, 'capability', $folder));
        if ($capability === null) {
            throw new ManifestRefused("The manifest of {$folder} names a capability there is not.");
        }
        $webhook = $data['webhook'] ?? null;
        if ($webhook !== null && ! is_array($webhook)) {
            throw new ManifestRefused("The manifest of {$folder} gives its webhook as something other than an object.");
        }
        $webhookVersion = $webhook === null ? null : self::text($webhook, 'contractVersion', $folder);
        $leastAuthority = $data['leastAuthority'] ?? null;
        if ($leastAuthority !== null && ! is_string($leastAuthority)) {
            throw new ManifestRefused("The manifest of {$folder} gives its least authority as something other than text.");
        }
        $settings = self::settings($data['settings'] ?? [], $folder);
        foreach ($settings as $setting) {
            if ($setting->secret && trim((string) $leastAuthority) === '') {
                throw new ManifestRefused("The manifest of {$folder} takes a secret, {$setting->key}, and does not state the least authority its key needs.");
            }
        }
        $local = $data['local'] ?? false;
        if (! is_bool($local)) {
            throw new ManifestRefused("The manifest of {$folder} says whether it is local as something other than true or false.");
        }
        $listensTo = self::hooks($data['listensTo'] ?? [], $folder);
        if ($listensTo !== []) {
            throw new ManifestRefused("The manifest of {$folder} listens to hooks, and nothing yet hands a hook to a provider.");
        }

        return new self(
            $name,
            self::text($data, 'version', $folder),
            $capability,
            self::text($data, 'contractVersion', $folder),
            self::text($data, 'class', $folder),
            self::abilities($data['abilities'] ?? [], $capability, $webhookVersion !== null, $folder),
            $settings,
            $leastAuthority,
            $webhookVersion,
            $listensTo,
            self::names($data['services'] ?? [], $folder, 'services'),
            $webhook === null ? [] : self::headers($webhook['headers'] ?? [], $folder),
            $local,
        );
    }

    /**
     * Whether it declares an ability.
     *
     * @param  ProviderAbility  $ability  The ability.
     */
    public function declares(ProviderAbility $ability): bool
    {
        return in_array($ability, $this->abilities, true);
    }

    /**
     * The setting it declares under a key, if it does.
     *
     * @param  string  $key  The key.
     */
    public function setting(string $key): ?ManifestSetting
    {
        foreach ($this->settings as $setting) {
            if ($setting->key === $key) {
                return $setting;
            }
        }

        return null;
    }

    /**
     * A field that must be text that is not empty.
     *
     * @param  array<array-key, mixed>  $data  The object.
     * @param  string  $field  The field.
     * @param  string  $folder  The folder, for the message.
     *
     * @throws ManifestRefused When it is missing, not text or empty.
     */
    private static function text(array $data, string $field, string $folder): string
    {
        $value = $data[$field] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new ManifestRefused("The manifest of {$folder} has no {$field}.");
        }

        return $value;
    }

    /**
     * The abilities, each one the capability's contract or the webhook receiver names.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of text.
     * @param  Capability  $capability  The capability.
     * @param  bool  $receivesCalls  Whether the provider receives calls.
     * @param  string  $folder  The folder, for the message.
     * @return list<ProviderAbility>
     *
     * @throws ManifestRefused When it is not a list of abilities there are.
     */
    private static function abilities(mixed $value, Capability $capability, bool $receivesCalls, string $folder): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ManifestRefused("The manifest of {$folder} gives its abilities as something other than a list.");
        }
        $known = [...$capability->abilities(), ...($receivesCalls ? WebhookReceiverAbility::cases() : [])];
        $abilities = [];
        foreach ($value as $item) {
            $found = null;
            foreach ($known as $ability) {
                if ($ability->value === $item) {
                    $found = $ability;
                }
            }
            if ($found === null) {
                throw new ManifestRefused("The manifest of {$folder} declares an ability its contracts do not name.");
            }
            if (! in_array($found, $abilities, true)) {
                $abilities[] = $found;
            }
        }

        return $abilities;
    }

    /**
     * The settings.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of objects.
     * @param  string  $folder  The folder, for the message.
     * @return list<ManifestSetting>
     *
     * @throws ManifestRefused When it is not a list of settings with keys of their own.
     */
    private static function settings(mixed $value, string $folder): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ManifestRefused("The manifest of {$folder} gives its settings as something other than a list.");
        }
        $settings = [];
        $keys = [];
        foreach ($value as $item) {
            if (! is_array($item)) {
                throw new ManifestRefused("The manifest of {$folder} has a setting that is not an object.");
            }
            $key = self::text($item, 'key', $folder);
            if (preg_match('/^[a-z][A-Za-z0-9]{0,63}$/', $key) !== 1 || in_array($key, $keys, true)) {
                throw new ManifestRefused("The manifest of {$folder} has a setting whose key is not lowerCamelCase or is given twice.");
            }
            $type = ProviderSettingType::tryFrom(self::text($item, 'type', $folder));
            $secret = $item['secret'] ?? false;
            $description = $item['description'] ?? '';
            if ($type === null || ! is_bool($secret) || ! is_string($description)) {
                throw new ManifestRefused("The manifest of {$folder} has a setting, {$key}, of a type there is not.");
            }
            $keys[] = $key;
            $settings[] = new ManifestSetting($key, $type, $secret, $description);
        }

        return $settings;
    }

    /**
     * A list of names, each text that is not empty, each once.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of text.
     * @param  string  $folder  The folder, for the message.
     * @param  string  $field  The field, for the message.
     * @return list<string>
     *
     * @throws ManifestRefused When it is not a list of names.
     */
    private static function names(mixed $value, string $folder, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ManifestRefused("The manifest of {$folder} gives its {$field} as something other than a list.");
        }
        $names = [];
        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new ManifestRefused("The manifest of {$folder} has one of its {$field} that is not a name.");
            }
            if (! in_array($item, $names, true)) {
                $names[] = $item;
            }
        }

        return $names;
    }

    /**
     * The headers a call keeps after the door, by lower-case name; never one that carries a credential.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of header names.
     * @param  string  $folder  The folder, for the message.
     * @return list<string>
     *
     * @throws ManifestRefused When it is not a list of header names, or names a credential's header.
     */
    private static function headers(mixed $value, string $folder): array
    {
        $headers = [];
        foreach (self::names($value, $folder, 'webhook headers') as $name) {
            $name = strtolower($name);
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name) !== 1 || in_array($name, self::CREDENTIAL_HEADERS, true)) {
                throw new ManifestRefused("The manifest of {$folder} keeps a header that is not a header's name or that carries a credential.");
            }
            if (! in_array($name, $headers, true)) {
                $headers[] = $name;
            }
        }

        return $headers;
    }

    /**
     * The hooks it listens to.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The field as decoded: a list of hook names.
     * @param  string  $folder  The folder, for the message.
     * @return list<HookName>
     *
     * @throws ManifestRefused When it is not a list of hooks there are.
     */
    private static function hooks(mixed $value, string $folder): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ManifestRefused("The manifest of {$folder} gives the hooks it listens to as something other than a list.");
        }
        $hooks = [];
        foreach ($value as $item) {
            $hook = is_string($item) ? HookName::tryFrom($item) : null;
            if ($hook === null) {
                throw new ManifestRefused("The manifest of {$folder} listens to a hook there is not.");
            }
            $hooks[] = $hook;
        }

        return $hooks;
    }
}
