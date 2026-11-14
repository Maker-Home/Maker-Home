<?php

declare(strict_types=1);

namespace App\Support\Secrets;

use App\Contracts\RandomSource;

/**
 * Encrypts and decrypts the system's stored secrets (docs/design.md SEC-4, SEC-64).
 *
 * The master key comes from `MH_ENCRYPTION_KEY` and from nowhere else (read in `config/app.php`); the
 * keyring is made when the process starts and refuses to exist without it. Nothing is encrypted under the master key itself:
 * each purpose has its own key, derived from the master key with the purpose's name and version as the
 * domain separator. Values are AES-256-GCM, with a fresh 12-byte nonce from the system's random source
 * and a 16-byte tag, written as `{enc:<masterVersion>.<purposeVersion>}` and then the base64 of nonce,
 * tag and ciphertext. The two versions in front say which keys made the value, so either key can be
 * replaced: a value is decrypted with the keys it names and encrypted again under the current ones.
 *
 * During a replacement of the master key the retired versions are given in `MH_ENCRYPTION_KEY_PREVIOUS`,
 * comma-separated in the same form, and are used only to decrypt. A value whose master version is in
 * neither variable cannot be read, and saying so is an exception, never a fallback.
 */
final class Keyring
{
    private const string CIPHER = 'aes-256-gcm';

    private const int NONCE_BYTES = 12;

    private const int TAG_BYTES = 16;

    /** @var array<int, MasterKey> Every master key this process holds, by version. */
    private readonly array $masterKeys;

    /**
     * @param  MasterKey  $currentKey  The key new values are encrypted under.
     * @param  list<MasterKey>  $retiredKeys  Keys kept for decrypting values made before a replacement.
     * @param  RandomSource  $random  Where each nonce comes from.
     *
     * @throws \InvalidArgumentException When two keys carry the same version.
     */
    public function __construct(
        private readonly MasterKey $currentKey,
        array $retiredKeys,
        private readonly RandomSource $random,
    ) {
        $byVersion = [$currentKey->version => $currentKey];
        foreach ($retiredKeys as $retired) {
            if (isset($byVersion[$retired->version])) {
                throw new \InvalidArgumentException("Master key version {$retired->version} is given twice.");
            }
            $byVersion[$retired->version] = $retired;
        }
        $this->masterKeys = $byVersion;
    }

    /**
     * The keyring from the environment's text, as `config/app.php` reads it.
     *
     * @param  ?string  $masterKeyText  `MH_ENCRYPTION_KEY`.
     * @param  ?string  $retiredKeysText  `MH_ENCRYPTION_KEY_PREVIOUS`, comma-separated; null for none.
     * @param  RandomSource  $random  Where each nonce comes from.
     *
     * @throws \RuntimeException When `MH_ENCRYPTION_KEY` is not set. There is no fallback key.
     * @throws \InvalidArgumentException When a key is not in the `<version>:<hex>` form.
     */
    public static function fromText(#[\SensitiveParameter] ?string $masterKeyText, #[\SensitiveParameter] ?string $retiredKeysText, RandomSource $random): self
    {
        if ($masterKeyText === null || trim($masterKeyText) === '') {
            throw new \RuntimeException('The environment variable MH_ENCRYPTION_KEY is not set, and the server cannot start without it. mh config generate-key makes one.');
        }

        return new self(MasterKey::fromText($masterKeyText), MasterKey::listFromText($retiredKeysText), $random);
    }

    /**
     * Encrypt a value for one purpose, under the current master key and the purpose's current version.
     *
     * @param  KeyPurpose  $purpose  What the value is for.
     * @param  string  $plaintext  The secret.
     * @return string The stored form, `{enc:M.P}` and base64.
     *
     * @throws \RuntimeException When the cipher fails.
     */
    public function encrypt(KeyPurpose $purpose, #[\SensitiveParameter] string $plaintext): string
    {
        $key = $this->currentKey->derive($purpose->context($purpose->version));
        $nonce = $this->random->bytes(self::NONCE_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, '', self::TAG_BYTES);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed.');
        }

        return $this->prefix($this->currentKey->version, $purpose->version).base64_encode($nonce.$tag.$ciphertext);
    }

    /**
     * Decrypt a stored value with the keys its prefix names.
     *
     * @param  KeyPurpose  $purpose  What the value is for; it must be the purpose it was encrypted for.
     * @param  string  $stored  The stored form.
     * @return string The secret.
     *
     * @throws UnreadableSecret When the value is not in the stored form, its master version is not held,
     *                          or it does not decrypt (a wrong purpose, a wrong key, or damage).
     */
    public function decrypt(KeyPurpose $purpose, string $stored): string
    {
        [$masterVersion, $purposeVersion, $payload] = $this->parse($stored);
        $masterKey = $this->masterKeys[$masterVersion] ?? null;
        if ($masterKey === null) {
            throw new UnreadableSecret("The value was encrypted under master key version {$masterVersion}, which this process does not hold.");
        }

        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < self::NONCE_BYTES + self::TAG_BYTES) {
            throw new UnreadableSecret('The encrypted value is damaged.');
        }
        $nonce = substr($raw, 0, self::NONCE_BYTES);
        $tag = substr($raw, self::NONCE_BYTES, self::TAG_BYTES);
        $ciphertext = substr($raw, self::NONCE_BYTES + self::TAG_BYTES);
        $key = $masterKey->derive($purpose->context($purposeVersion));

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plaintext === false) {
            throw new UnreadableSecret('The value does not decrypt: the wrong purpose, the wrong key, or damage.');
        }

        return $plaintext;
    }

    /**
     * Whether a stored value is in the encrypted form.
     *
     * @param  string  $stored  The stored value.
     */
    public function isEncrypted(string $stored): bool
    {
        return preg_match('/^\{enc:[1-9][0-9]*\.[1-9][0-9]*\}/', $stored) === 1;
    }

    /**
     * Whether a stored value was made under keys other than the current ones, and should be encrypted
     * again. A value not in the stored form is under no current key, so it is answered yes: a walk of a
     * store then names it with its store and id, and encrypting it again fails on that one value alone.
     *
     * @param  KeyPurpose  $purpose  What the value is for.
     * @param  string  $stored  The stored form.
     */
    public function needsReencryption(KeyPurpose $purpose, string $stored): bool
    {
        if (! $this->isEncrypted($stored)) {
            return true;
        }
        [$masterVersion, $purposeVersion] = $this->parse($stored);

        return $masterVersion !== $this->currentKey->version || $purposeVersion !== $purpose->version;
    }

    /**
     * Whether this process holds the master key a stored value names, current or retired: one it does not
     * hold cannot be read here, and saying so is the caller's.
     *
     * @param  string  $stored  The stored form, or its keys alone (`{enc:M.P}`).
     *
     * @throws UnreadableSecret When the value is not in the stored form.
     */
    public function holdsMasterKeyOf(string $stored): bool
    {
        return isset($this->masterKeys[$this->masterVersionOf($stored)]);
    }

    /**
     * The version of the master key a stored value names.
     *
     * @param  string  $stored  The stored form, or its keys alone (`{enc:M.P}`).
     *
     * @throws UnreadableSecret When the value is not in the stored form.
     */
    public function masterVersionOf(string $stored): int
    {
        return $this->parse($stored)[0];
    }

    /**
     * The derived key itself, for a purpose that signs or authenticates its own payloads rather than
     * storing an encrypted value.
     *
     * @param  KeyPurpose  $purpose  What the key is for.
     * @param  ?int  $purposeVersion  The version wanted; the purpose's current one when null.
     * @return string 32 raw bytes, under the current master key.
     */
    public function derivedKey(KeyPurpose $purpose, ?int $purposeVersion = null): string
    {
        return $this->currentKey->derive($purpose->context($purposeVersion ?? $purpose->version));
    }

    /**
     * The version of the master key new values are encrypted under.
     */
    public function currentMasterVersion(): int
    {
        return $this->currentKey->version;
    }

    /**
     * The versions of the retired master keys this process holds, from `MH_ENCRYPTION_KEY_PREVIOUS`, in
     * ascending order: none outside a replacement.
     *
     * @return list<int>
     */
    public function retiredMasterVersions(): array
    {
        $versions = array_values(array_diff(array_keys($this->masterKeys), [$this->currentKey->version]));
        sort($versions);

        return $versions;
    }

    /**
     * The prefix of a stored value.
     *
     * @param  int  $masterVersion  The master key's version.
     * @param  int  $purposeVersion  The purpose's version.
     */
    private function prefix(int $masterVersion, int $purposeVersion): string
    {
        return '{enc:'.$masterVersion.'.'.$purposeVersion.'}';
    }

    /**
     * Split a stored value into its two versions and its payload.
     *
     * @param  string  $stored  The stored form.
     * @return array{0: int, 1: int, 2: string}
     *
     * @throws UnreadableSecret When the value is not in the stored form.
     */
    private function parse(string $stored): array
    {
        if (preg_match('/^\{enc:([1-9][0-9]*)\.([1-9][0-9]*)\}(.*)$/s', $stored, $parts) !== 1) {
            throw new UnreadableSecret('The value is not in the encrypted form {enc:<master>.<purpose>}.');
        }

        return [(int) $parts[1], (int) $parts[2], $parts[3]];
    }

    /**
     * The versions only: no key bytes in a dump.
     *
     * @return array<string, list<int>>
     */
    public function __debugInfo(): array
    {
        return ['masterVersions' => array_keys($this->masterKeys)];
    }

    /**
     * Never serialized: `serialize()` would carry the key bytes into a cache, a queue or a log.
     * `var_export()` writes the master keys, which hold their bytes where it does not reach
     * ({@see MasterKey}).
     *
     * @return array<string, mixed>
     *
     * @throws \LogicException Always.
     */
    public function __serialize(): array
    {
        throw new \LogicException('Key material is never serialized.');
    }
}
