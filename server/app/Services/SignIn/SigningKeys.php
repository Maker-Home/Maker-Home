<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\Settings\ReencryptableStore;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Settings\StoredSecret;
use App\Support\SignIn\SigningKeyPair;

/**
 * The key pair that signs people's tokens (docs/design.md API-15, SEC-4, SEC-29, SEC-64): made when the
 * system is installed, replaced in one step, and loaded at every start, so the one master key still
 * starts the server.
 *
 * The pair is kept in one file the keyring seals: both halves, encrypted under a key derived from the
 * master key for this purpose, with the master key's version written before it, so replacing the master
 * key leaves it readable through the retired one and `--replace` seals it again. It is a file and not a
 * secret setting because it is made by `mh db install`, before anyone exists for a setting's audit
 * entry to name, and because only the server that signs and checks tokens reads it. It is written whole
 * to a file beside it and renamed into place, readable by its owner alone, so a reader never sees half
 * a pair. Neither half is ever logged, put in an audit entry or answered.
 *
 * Replacing the pair stops every token and every personal token at once, since the server checks a
 * token against one public key; sign-in sessions go on, and a client renews and carries on.
 *
 * It is one of the stores `mh oneoff reencrypt-secrets` walks: a pair sealed under a retired master key
 * is counted, and sealed again as it is, so no token stops and the retired key can be taken out.
 */
final readonly class SigningKeys implements ReencryptableStore
{
    /** What names the pair among the values the store holds. */
    public const string SECRET_ID = 'tokenSigningKeyPair';

    /** How many bits the RSA key has. */
    private const int BITS = 4096;

    /**
     * @param  Keyring  $keyring  Seals and opens the file.
     * @param  string  $path  Where the sealed file is kept.
     */
    public function __construct(
        private Keyring $keyring,
        private string $path,
    ) {}

    /**
     * The purpose the file is sealed for.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose('tokenSigningKey', 1);
    }

    /**
     * Whether a pair is in place.
     *
     * @phpstan-impure
     */
    public function exist(): bool
    {
        return is_file($this->path);
    }

    /**
     * The pair in place, or null when none has been made. It reads the file each time.
     *
     * @phpstan-impure
     *
     * @throws \RuntimeException When the file is there and cannot be read or opened.
     */
    public function load(): ?SigningKeyPair
    {
        if (! $this->exist()) {
            return null;
        }
        $sealed = file_get_contents($this->path);
        if ($sealed === false) {
            throw new \RuntimeException('The token signing key pair is in place and could not be read.');
        }
        $pair = json_decode($this->keyring->decrypt(self::purpose(), trim($sealed)), true);
        if (! is_array($pair) || ! is_string($pair['private'] ?? null) || ! is_string($pair['public'] ?? null)) {
            throw new \RuntimeException('The token signing key pair is in place and is not a pair.');
        }

        return new SigningKeyPair($pair['private'], $pair['public']);
    }

    /**
     * Make a new pair and put it in place, replacing any there.
     *
     * @throws \RuntimeException When the key cannot be made or the file cannot be written.
     */
    public function make(): SigningKeyPair
    {
        $key = openssl_pkey_new(['private_key_bits' => self::BITS, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || ! openssl_pkey_export($key, $private)) {
            throw new \RuntimeException('OpenSSL could not make the token signing key.');
        }
        $details = openssl_pkey_get_details($key);
        if ($details === false || ! is_string($details['key'] ?? null)) {
            throw new \RuntimeException('OpenSSL could not give the public half of the token signing key.');
        }
        /** @var string $private The key OpenSSL wrote out. */
        $pair = new SigningKeyPair($private, $details['key']);
        $this->write($pair);

        return $pair;
    }

    /**
     * Whether the pair in place was sealed under a master key that is no longer the current one.
     *
     * @throws \RuntimeException When the file cannot be read.
     */
    public function needsResealing(): bool
    {
        if (! $this->exist()) {
            return false;
        }
        $sealed = file_get_contents($this->path);
        if ($sealed === false) {
            throw new \RuntimeException('The token signing key pair is in place and could not be read.');
        }

        return $this->keyring->needsReencryption(self::purpose(), trim($sealed));
    }

    /**
     * Seal the pair in place again under the current master key, as it is.
     *
     * @throws \RuntimeException When there is none, or it cannot be read or written.
     */
    public function reseal(): void
    {
        $pair = $this->load() ?? throw new \RuntimeException('No token signing key pair is in place to seal again.');
        $this->write($pair);
    }

    /**
     * What the store holds, for the operator.
     */
    #[\Override]
    public function name(): string
    {
        return 'Token signing key pair';
    }

    /**
     * The pair, when it is sealed under a retired master key.
     *
     * @return list<StoredSecret>
     *
     * @throws \RuntimeException When the file cannot be read.
     */
    #[\Override]
    public function underOldKeys(): array
    {
        if (! $this->needsResealing()) {
            return [];
        }
        $sealed = file_get_contents($this->path);

        return [new StoredSecret(self::SECRET_ID, StoredSecret::keysOf(trim((string) $sealed)))];
    }

    /**
     * None: the pair is kept in a file.
     *
     * @return list<string>
     */
    #[\Override]
    public function reaches(): array
    {
        return [];
    }

    /**
     * The pair can be sealed again.
     */
    #[\Override]
    public function canReencrypt(): bool
    {
        return true;
    }

    /**
     * Seal the pair again under the current master key, read fresh from its file.
     *
     * @param  StoredSecret  $secret  The pair, as {@see underOldKeys()} named it.
     * @return bool Whether it was sealed again; false when it is under the current key already or gone.
     *
     * @throws \RuntimeException When it cannot be read, opened or written.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        if ($secret->id !== self::SECRET_ID || ! $this->needsResealing()) {
            return false;
        }
        $this->reseal();

        return true;
    }

    /**
     * Write a pair, sealed, whole, readable by its owner alone.
     *
     * @param  SigningKeyPair  $pair  The pair.
     *
     * @throws \RuntimeException When the file cannot be written.
     */
    private function write(SigningKeyPair $pair): void
    {
        $folder = dirname($this->path);
        if (! is_dir($folder) && ! mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new \RuntimeException('The folder for the token signing key pair could not be made.');
        }
        $sealed = $this->keyring->encrypt(self::purpose(), json_encode(['private' => $pair->privateKey, 'public' => $pair->publicKey], JSON_THROW_ON_ERROR));
        $partial = $this->path.'.'.bin2hex(random_bytes(8));
        $previous = umask(0077);
        try {
            if (file_put_contents($partial, $sealed."\n") === false || ! rename($partial, $this->path)) {
                throw new \RuntimeException('The token signing key pair could not be written.');
            }
        } finally {
            umask($previous);
            if (is_file($partial)) {
                unlink($partial);
            }
        }
    }
}
