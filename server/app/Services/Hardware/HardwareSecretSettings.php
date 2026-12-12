<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Contracts\Settings\ReencryptableStore;
use App\Models\Hardware\Hardware;
use App\Support\Hardware\HardwareSettingValues;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\StoredSecret;

/**
 * The secret settings of hardware (docs/design.md HW-17, SEC-4, SEC-64, AUD-9), and their store, which is
 * re-encryptable. The text of each secret setting that is set is kept, by name, as one JSON object
 * encrypted under the keyring for its own purpose, in `hardware.encrypted_settings`, whose audit class is
 * secret, so the audit trail says it changed and never holds it. The piece's settings keep true in a
 * secret's place, so every answer but one is given from them and nothing is decrypted. The one is the
 * piece's own read with its own key ({@see ownValues()}), which is given each secret's text.
 */
final readonly class HardwareSecretSettings implements ReencryptableStore
{
    /** The purpose of the key the secrets are encrypted under. */
    public const string ENCRYPTION_PURPOSE_NAME = 'hardwareSecretSettings';

    /**
     * @param  Keyring  $keyring  Encrypts and decrypts the secrets.
     */
    public function __construct(private Keyring $keyring) {}

    /**
     * The purpose the secrets are encrypted for.
     */
    public static function encryptionPurpose(): KeyPurpose
    {
        return new KeyPurpose(self::ENCRYPTION_PURPOSE_NAME, 1);
    }

    /**
     * The secrets, as a piece's row keeps them.
     *
     * @param  array<string, string>  $secrets  The text of each secret that is set, by name.
     * @return ?string Null where none is set.
     */
    public function encrypt(#[\SensitiveParameter] array $secrets): ?string
    {
        if ($secrets === []) {
            return null;
        }
        ksort($secrets);

        return $this->keyring->encrypt(self::encryptionPurpose(), json_encode($secrets, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The text of each secret setting of a piece that is set, by name, read back from its row.
     *
     * @param  Hardware  $hardware  The piece.
     * @return array<string, string>
     *
     * @throws UnreadableSecret When they do not decrypt with the keys this process holds.
     */
    public function of(Hardware $hardware): array
    {
        if ($hardware->encrypted_settings === null) {
            return [];
        }
        $read = json_decode($this->keyring->decrypt(self::encryptionPurpose(), $hardware->encrypted_settings), true, 4, JSON_THROW_ON_ERROR);
        $secrets = [];
        foreach (is_array($read) ? $read : [] as $name => $text) {
            if (is_string($text)) {
                $secrets[(string) $name] = $text;
            }
        }

        return $secrets;
    }

    /**
     * A piece's settings as its own key reads them (HW-7): as every answer gives them, each secret that is
     * set as its text.
     *
     * @param  Hardware  $hardware  The piece the calling key is tied to.
     * @return array<string, int|string|bool|null>
     *
     * @throws UnreadableSecret When its secrets do not decrypt with the keys this process holds.
     */
    public function ownValues(Hardware $hardware): array
    {
        $values = $hardware->settingValues();
        $secrets = in_array(true, $values, true) ? $this->of($hardware) : [];
        foreach ($values as $name => $value) {
            if ($value === true) {
                $values[$name] = $secrets[$name] ?? null;
            }
        }

        return $values;
    }

    /**
     * Keep a piece's settings sent, in place of those it had, where they change anything: the values, and
     * the secrets sent, a secret left out kept as it is. The same values and secrets write nothing. The
     * caller holds the piece's lock, has its actor set, and has checked the values against the type's list.
     *
     * @param  Hardware  $hardware  The piece, locked.
     * @param  array<array-key, mixed>  $sent  The values sent, by name, checked.
     *
     * @throws UnreadableSecret When its secrets do not decrypt with the keys this process holds.
     */
    public function keep(Hardware $hardware, array $sent): void
    {
        $type = $hardware->typeOf();
        $current = $hardware->settingValues();
        $kept = HardwareSettingValues::kept($type, $sent, $current);
        $sentSecrets = HardwareSettingValues::secretsSent($type, $sent);
        $secrets = $sentSecrets === [] ? [] : $this->of($hardware);
        $before = $secrets;
        foreach ($sentSecrets as $name => $text) {
            if ($text === null) {
                unset($secrets[$name]);
            } else {
                $secrets[$name] = $text;
            }
        }
        ksort($before);
        ksort($secrets);
        $secretsChanged = $secrets !== $before;
        if ($kept !== $current || $secretsChanged) {
            $hardware->keepSettings($kept, $secretsChanged ? $this->encrypt($secrets) : $hardware->encrypted_settings);
        }
    }

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Hardware secret settings';
    }

    /**
     * The pieces' secrets under old keys, read a chunk at a time.
     *
     * @return iterable<StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): iterable
    {
        foreach (Hardware::query()->whereNotNull('encrypted_settings')->orderBy('id')->lazyById() as $hardware) {
            if ($hardware->encrypted_settings !== null && $this->keyring->needsReencryption(self::encryptionPurpose(), $hardware->encrypted_settings)) {
                yield new StoredSecret($hardware->public_id, StoredSecret::keysOf($hardware->encrypted_settings));
            }
        }
    }

    /**
     * The hardware's encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return ['hardware.encrypted_settings'];
    }

    /**
     * It can.
     */
    #[\Override]
    public function canReencrypt(): bool
    {
        return true;
    }

    /**
     * Encrypt one piece's secrets again, read under its row's lock. The caller is inside a transaction, with
     * its actor set.
     *
     * @param  StoredSecret  $secret  A piece {@see listUnderOldKeys()} named.
     * @return bool False when they are under the current keys already.
     *
     * @throws UnreadableSecret When they do not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $hardware = Hardware::query()->where('public_id', $secret->id)->lockForUpdate()->first();
        if ($hardware === null || $hardware->encrypted_settings === null || ! $this->keyring->needsReencryption(self::encryptionPurpose(), $hardware->encrypted_settings)) {
            return false;
        }
        $hardware->encrypted_settings = $this->encrypt($this->of($hardware));
        $hardware->save();

        return true;
    }
}
