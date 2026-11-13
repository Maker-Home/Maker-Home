<?php

declare(strict_types=1);

namespace App\Support\Secrets;

/**
 * One version of the master encryption key, as `MH_ENCRYPTION_KEY` carries it: `<version>:<hex>`, a
 * whole number from 1 up, a colon, and 64 hexadecimal digits (32 bytes).
 *
 * The bytes never appear in a dump, a stack trace, `serialize()` or `var_export()`: they are held
 * inside a closure, whose captured values `var_export()` does not write, and read only by the methods
 * that use them.
 */
final readonly class MasterKey
{
    /** The length of the key, in bytes. */
    public const int BYTES = 32;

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
            throw new \InvalidArgumentException('A master key version is a whole number from 1 up.');
        }
        if (strlen($bytes) !== self::BYTES) {
            throw new \InvalidArgumentException('A master key is exactly 32 bytes.');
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
            throw new \InvalidArgumentException('A master key is written <version>:<64 hexadecimal digits>, such as mh config generate-key prints.');
        }

        return new self((int) $parts[1], (string) hex2bin($parts[2]));
    }

    /**
     * Read a comma-separated list of keys, as `MH_ENCRYPTION_KEY_PREVIOUS` carries the retired ones.
     *
     * @param  ?string  $text  The list; null or blank for none. Blank entries are skipped.
     * @return list<self>
     *
     * @throws \InvalidArgumentException When an entry is not a key.
     */
    public static function listFromText(#[\SensitiveParameter] ?string $text): array
    {
        $keys = [];
        foreach (explode(',', $text ?? '') as $entry) {
            if (trim($entry) !== '') {
                $keys[] = self::fromText($entry);
            }
        }

        return $keys;
    }

    /**
     * The key in its environment form, for `mh config generate-key` to print.
     *
     * @return string `<version>:<hex>`.
     */
    public function toText(): string
    {
        return $this->version.':'.bin2hex(($this->bytes)());
    }

    /**
     * Derive the key for one purpose and version (SEC-4: one derived key per purpose).
     *
     * @param  string  $context  The purpose's name and version, the domain separator.
     * @return string 32 raw bytes.
     */
    public function derive(string $context): string
    {
        return sodium_crypto_generichash($context, ($this->bytes)(), self::BYTES);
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
     * Never serialized: `serialize()` would carry the key bytes into a cache, a queue or a log. (A closure
     * cannot be serialized either; this says so plainly.)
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
