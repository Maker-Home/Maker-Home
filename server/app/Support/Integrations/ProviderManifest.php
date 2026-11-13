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
 *       "webhook": {"contractVersion": "1"},
 *       "listensTo": ["person.updated"]
 *     }
 *
 * `webhook` is null or left out for a provider that receives no calls; `abilities` may hold those of
 * its capability and, for one that receives calls, those of the webhook receiver. Reading refuses a
 * manifest whose fields are missing or of the wrong kind, whose name is not its folder's, whose
 * capability, ability, setting type or hook is not one there is, or whose settings repeat a key. Whether
 * its versions and its class fit the contracts is a separate question the registry asks, so a provider
 * built for another version is listed and refused, never hidden.
 */
final readonly class ProviderManifest
{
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

        return new self(
            $name,
            self::text($data, 'version', $folder),
            $capability,
            self::text($data, 'contractVersion', $folder),
            self::text($data, 'class', $folder),
            self::abilities($data['abilities'] ?? [], $capability, $webhookVersion !== null, $folder),
            self::settings($data['settings'] ?? [], $folder),
            $leastAuthority,
            $webhookVersion,
            self::hooks($data['listensTo'] ?? [], $folder),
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
