<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ProviderSettings;
use App\Models\Integrations\ProviderRecord;
use App\Models\Integrations\ProviderSetting;
use App\Support\Integrations\InstalledProvider;
use App\Support\Integrations\ProviderManifest;
use App\Support\Integrations\ProviderSettingView;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;

/**
 * The values of the providers' settings (docs/design.md INT-6, SEC-4, SEC-64): the one place they are
 * read and written.
 *
 * Only a key the provider's manifest declares has a value. A secret is stored encrypted through the
 * keyring under its own purpose, and a value once stored encrypted is encrypted on every later write,
 * even when a newer manifest no longer calls it a secret. The views an admin reads never carry a secret's
 * value; only the provider is handed it, decrypted, in its {@see ProviderSettings}.
 */
final readonly class ProviderSettingValues
{
    /** The purpose of the key the secrets are encrypted under. */
    public const string PURPOSE_NAME = 'providerSettings';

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
     * A provider's settings as saved, secrets decrypted, for the provider alone.
     *
     * @param  InstalledProvider  $provider  The provider.
     *
     * @throws \RuntimeException When a secret does not decrypt.
     */
    public function settingsOf(InstalledProvider $provider): ProviderSettings
    {
        $values = [];
        foreach ($this->stored($provider) as $key => $row) {
            if ($provider->manifest->setting($key) !== null) {
                $values[$key] = $this->valueOf($row);
            }
        }

        return new ProviderSettings($values);
    }

    /**
     * A provider's settings as an admin may see them, one for each its manifest declares, in its order.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return list<ProviderSettingView>
     */
    public function views(InstalledProvider $provider): array
    {
        $stored = $this->stored($provider);
        $views = [];
        foreach ($provider->manifest->settings as $setting) {
            $row = $stored[$setting->key] ?? null;
            $secret = $setting->secret || $row?->encrypted_value !== null;
            $views[] = new ProviderSettingView(
                $setting->key,
                $setting->type,
                $setting->description,
                $secret,
                $row !== null,
                $row === null || $secret ? null : $this->valueOf($row),
            );
        }

        return $views;
    }

    /**
     * Give some of a provider's settings new values; a null takes a value away. The values were checked
     * against the manifest by the caller. The caller is inside the operation's transaction, with its
     * actor set.
     *
     * @param  ProviderRecord  $record  The provider's record.
     * @param  ProviderManifest  $manifest  Its manifest.
     * @param  array<string, string|int|float|bool|null>  $values  The values, by key.
     * @return list<string> The keys whose stored value this wrote or took away, in the order given; a
     *                      value equal to the one stored, and a null for a key with none, are not among them.
     *
     * @throws \InvalidArgumentException When a key is not one the manifest declares.
     */
    public function change(ProviderRecord $record, ProviderManifest $manifest, #[\SensitiveParameter] array $values): array
    {
        $written = [];
        $stored = [];
        foreach (ProviderSetting::query()->where('provider_id', $record->id)->lockForUpdate()->get() as $row) {
            $stored[$row->key] = $row;
        }
        foreach ($values as $key => $value) {
            $setting = $manifest->setting($key);
            if ($setting === null) {
                throw new \InvalidArgumentException("The provider {$manifest->name} declares no setting {$key}.");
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
            $row ??= new ProviderSetting(['provider_id' => $record->id, 'key' => $key]);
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
     * @return list<ProviderSetting>
     */
    public function secretsUnderOldKeys(): array
    {
        $found = [];
        foreach (ProviderSetting::query()->whereNotNull('encrypted_value')->orderBy('id')->get() as $row) {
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
        $row = ProviderSetting::query()->where('public_id', $publicId)->lockForUpdate()->first();
        if ($row === null || $row->encrypted_value === null || ! $this->keyring->needsReencryption(self::purpose(), $row->encrypted_value)) {
            return false;
        }
        $row->encrypted_value = $this->keyring->encrypt(self::purpose(), $this->keyring->decrypt(self::purpose(), $row->encrypted_value));
        $row->save();

        return true;
    }

    /**
     * A provider's stored rows, by key.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return array<string, ProviderSetting>
     */
    private function stored(InstalledProvider $provider): array
    {
        if ($provider->recordId === null) {
            return [];
        }
        $rows = [];
        foreach (ProviderSetting::query()->where('provider_id', $provider->recordId)->get() as $row) {
            $rows[$row->key] = $row;
        }

        return $rows;
    }

    /**
     * A stored row's value, decrypted when it is a secret.
     *
     * @param  ProviderSetting  $row  The row.
     *
     * @throws \RuntimeException When a secret does not decrypt, or the value is not a plain JSON value.
     */
    private function valueOf(ProviderSetting $row): string|int|float|bool
    {
        $json = $row->encrypted_value === null ? (string) $row->value : $this->keyring->decrypt(self::purpose(), $row->encrypted_value);
        $value = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        if (! is_string($value) && ! is_int($value) && ! is_float($value) && ! is_bool($value)) {
            throw new \RuntimeException("The stored value of the setting {$row->key} is not a plain value.");
        }

        return $value;
    }
}
