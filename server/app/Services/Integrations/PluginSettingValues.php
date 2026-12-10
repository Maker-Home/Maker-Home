<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PluginSettings;
use App\Models\Integrations\PluginRecord;
use App\Models\Integrations\PluginSetting;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginManifest;
use App\Support\Integrations\PluginSettingView;
use App\Support\Integrations\SettingPicks;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * The values of the plugins' settings (docs/design.md INT-6, SEC-4, SEC-64): the one place they are
 * read and written.
 *
 * Only a key the plugin's manifest declares has a value. A secret is stored encrypted through the
 * keyring under its own purpose, and a value once stored encrypted is encrypted on every later write,
 * even when a newer manifest no longer calls it a secret. The views an admin reads never carry a secret's
 * value; only the plugin is handed it, decrypted, in its {@see PluginSettings}.
 *
 * Where a development site forces a plugin's dev mode setting on ({@see InstalledPlugin::$devModeValue}), that setting
 * reads as the site decides, for the plugin and for an admin alike, whatever is stored, and an admin's view
 * of it marks it as one that cannot be changed here (D278).
 */
final readonly class PluginSettingValues
{
    /** The purpose of the key the secrets are encrypted under. */
    public const string PURPOSE_NAME = 'pluginSettings';

    /**
     * @param  Keyring  $keyring  Encrypts and decrypts the secrets.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The purpose the secrets are encrypted for.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }

    /**
     * A plugin's settings as saved, secrets decrypted, for the plugin alone.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     *
     * @throws \RuntimeException When a secret does not decrypt.
     */
    public function settingsOf(InstalledPlugin $plugin): PluginSettings
    {
        $values = [];
        foreach ($this->stored($plugin) as $key => $row) {
            if ($plugin->manifest->setting($key) !== null) {
                $values[$key] = $this->valueOf($row);
            }
        }
        if ($plugin->devModeValue !== null && $plugin->manifest->devModeSetting !== null) {
            $values[$plugin->manifest->devModeSetting] = $plugin->devModeValue;
        }

        return new PluginSettings($values);
    }

    /**
     * A plugin's settings as an admin may see them, one for each its manifest declares, in its order.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return list<PluginSettingView>
     */
    public function views(InstalledPlugin $plugin): array
    {
        $stored = $this->stored($plugin);
        $views = [];
        foreach ($plugin->manifest->settings as $setting) {
            $row = $stored[$setting->key] ?? null;
            $secret = $setting->secret || $row?->encrypted_value !== null;
            $decided = $plugin->devModeValue !== null && $setting->key === $plugin->manifest->devModeSetting;
            $views[] = new PluginSettingView(
                $setting->key,
                $setting->type,
                $setting->description,
                $secret,
                $decided || $row !== null,
                match (true) {
                    $decided => $plugin->devModeValue,
                    $row === null || $secret => null,
                    default => $this->valueOf($row),
                },
                ! $decided,
            );
        }

        return $views;
    }

    /**
     * Give some of a plugin's settings new values; a null takes a value away. The values were checked
     * against the manifest by the caller. The caller is inside the operation's transaction, with its
     * actor set.
     *
     * @param  PluginRecord  $record  The plugin's record.
     * @param  PluginManifest  $manifest  Its manifest.
     * @param  array<string, string|int|float|bool|array<array-key, mixed>|null>  $values  The values, by key; a pick or a map of picks as
     *                                                                                     {@see SettingPicks} made it.
     * @return list<string> The keys whose stored value this wrote or took away, in the order given; a
     *                      value equal to the one stored, and a null for a key with none, are not among them.
     *
     * @throws \InvalidArgumentException When a key is not one the manifest declares.
     */
    public function change(PluginRecord $record, PluginManifest $manifest, #[\SensitiveParameter] array $values): array
    {
        $written = [];
        $stored = [];
        foreach (PluginSetting::query()->where('plugin_id', $record->id)->lockForUpdate()->get() as $row) {
            $stored[$row->key] = $row;
        }
        foreach ($values as $key => $value) {
            $setting = $manifest->setting($key);
            if ($setting === null) {
                throw new \InvalidArgumentException("The plugin {$manifest->name} declares no setting {$key}.");
            }
            $row = $stored[$key] ?? null;
            if ($value === null) {
                if ($row !== null) {
                    $row->delete();
                    $written[] = $key;
                }

                continue;
            }
            if ($row !== null && $this->valueOf($row) === $value) {
                continue;
            }
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $row ??= new PluginSetting(['plugin_id' => $record->id, 'key' => $key]);
            if ($setting->secret || $row->encrypted_value !== null) {
                $row->value = null;
                $row->encrypted_value = $this->keyring->encrypt(self::purpose(), $json);
            } else {
                $row->value = $json;
                $row->encrypted_value = null;
            }
            $row->save();
            $written[] = $key;
        }

        return $written;
    }

    /**
     * The secret values stored under keys other than the current ones (SEC-64).
     *
     * @return list<PluginSetting>
     */
    public function secretsUnderOldKeys(): array
    {
        $found = [];
        foreach (PluginSetting::query()->whereNotNull('encrypted_value')->orderBy('id')->get() as $row) {
            if ($this->keyring->needsReencryption(self::purpose(), (string) $row->encrypted_value)) {
                $found[] = $row;
            }
        }

        return $found;
    }

    /**
     * Encrypt one stored secret again under the current keys. The caller is inside a transaction, with
     * its actor set.
     *
     * @param  string  $publicId  The stored value's public id.
     * @return bool Whether it was under old keys and is now under the current ones.
     *
     * @throws \RuntimeException When it does not decrypt.
     */
    public function reencrypt(string $publicId): bool
    {
        $row = PluginSetting::query()->where('public_id', $publicId)->lockForUpdate()->first();
        if ($row === null || $row->encrypted_value === null || ! $this->keyring->needsReencryption(self::purpose(), $row->encrypted_value)) {
            return false;
        }
        $row->encrypted_value = $this->keyring->encrypt(self::purpose(), $this->keyring->decrypt(self::purpose(), $row->encrypted_value));
        $row->save();

        return true;
    }

    /**
     * A plugin's stored rows, by key.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @return array<string, PluginSetting>
     */
    private function stored(InstalledPlugin $plugin): array
    {
        if ($plugin->recordId === null) {
            return [];
        }
        $rows = [];
        foreach (PluginSetting::query()->where('plugin_id', $plugin->recordId)->get() as $row) {
            $rows[$row->key] = $row;
        }

        return $rows;
    }

    /**
     * A stored row's value, decrypted when it is a secret.
     *
     * @param  PluginSetting  $row  The row.
     * @return string|int|float|bool|array<array-key, mixed> A pick or a map of picks is an array (INT-17).
     *
     * @throws \RuntimeException When a secret does not decrypt, or the value is not a JSON value a setting holds.
     */
    private function valueOf(PluginSetting $row): string|int|float|bool|array
    {
        $json = $row->encrypted_value === null ? (string) $row->value : $this->keyring->decrypt(self::purpose(), $row->encrypted_value);
        $value = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
        if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value) && ! is_array($value)) {
            throw new \RuntimeException("The stored value of the setting {$row->key} is not a value a setting holds.");
        }

        return $value;
    }
}
