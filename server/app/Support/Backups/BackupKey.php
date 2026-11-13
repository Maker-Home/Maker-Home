<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Support\Secrets\MasterKey;

/**
 * The backups' own key (docs/design.md OPS-3, OPS-30, SEC-64), as `MH_BACKUP_KEY` carries it:
 * `<version>:<hex>`, a whole number from 1 up, a colon, and 64 hexadecimal digits (32 bytes), the form
 * of the master key. It is not the master key, and nothing else is encrypted with it.
 *
 * A backup names the version of the key that made it, so a backup made before the key was replaced
 * says so plainly. The bytes never appear in a dump, a stack trace, `serialize()` or `var_export()`:
 * they are held inside a closure and read only to derive the key a backup is encrypted under.
 */
final readonly class BackupKey
{
    /** The length of the key, in bytes. */
    public const int BYTES = 32;

    /** What the key a backup is encrypted under is derived for: one purpose, one version. */
    private const string STREAM_CONTEXT = 'backups.stream.1';

    /** @var \Closure(): string Gives the 32 key bytes. */
    private \Closure $bytes;

    /**
     * @param  int  $version  The key's version, from 1 up.
     * @param  string  $bytes  The 32 key bytes.
     *
     * @throws \InvalidArgumentException When the version is below 1 or the bytes are not 32.
     */
    public function __construct(
        public int $version,
        #[\SensitiveParameter] string $bytes,
    ) {
        if ($version < 1) {
            throw new \InvalidArgumentException('A backup key version is a whole number from 1 up.');
        }
        if (strlen($bytes) !== self::BYTES) {
            throw new \InvalidArgumentException('A backup key is exactly 32 bytes.');
        }
        $this->bytes = static fn (): string => $bytes;
    }

    /**
     * Read the key from its environment form.
     *
     * @param  string  $text  `<version>:<hex>`.
     *
     * @throws \InvalidArgumentException When the text is not that shape. The message never repeats it.
     */
    public static function fromText(#[\SensitiveParameter] string $text): self
    {
        if (preg_match('/^([1-9][0-9]{0,8}):([0-9a-fA-F]{64})$/', trim($text), $parts) !== 1) {
            throw new \InvalidArgumentException('MH_BACKUP_KEY is written <version>:<64 hexadecimal digits>, the form mh config generate-key prints.');
        }

        return new self((int) $parts[1], (string) hex2bin($parts[2]));
    }

    /**
     * Read a comma-separated list of keys, as `MH_BACKUP_KEY_PREVIOUS` carries the retired ones.
     *
     * @param  ?string  $text  The list; null or blank for none. Blank entries are skipped.
     * @return list<self>
     *
     * @throws \InvalidArgumentException When an entry is not a key. The message never repeats it.
     */
    public static function listFromText(#[\SensitiveParameter] ?string $text): array
    {
        $keys = [];
        foreach (explode(',', $text ?? '') as $entry) {
            if (trim($entry) !== '') {
                try {
                    $keys[] = self::fromText($entry);
                } catch (\InvalidArgumentException) {
                    throw new \InvalidArgumentException('MH_BACKUP_KEY_PREVIOUS is a comma-separated list of keys, each written <version>:<64 hexadecimal digits>.');
                }
            }
        }

        return $keys;
    }

    /**
     * Whether this key's bytes are those of a master key, which a backup key must never be (OPS-30): a
     * backup alone would then open every secret the system keeps.
     *
     * @param  MasterKey  $master  A version of the master key.
     */
    public function sameBytesAs(MasterKey $master): bool
    {
        $text = $master->toText();

        return hash_equals(($this->bytes)(), (string) hex2bin(substr($text, (int) strpos($text, ':') + 1)));
    }

    /**
     * The key a backup's stream is encrypted under, derived from this one for that purpose alone.
     *
     * @return string 32 raw bytes.
     */
    public function streamKey(): string
    {
        return sodium_crypto_generichash(self::STREAM_CONTEXT, ($this->bytes)(), self::BYTES);
    }

    /**
     * The version only: the bytes stay out of every dump.
     *
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        return ['version' => $this->version];
    }

    /**
     * Never serialized: `serialize()` would carry the key bytes into a cache, a queue or a log.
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
