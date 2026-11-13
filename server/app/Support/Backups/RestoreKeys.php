<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Contracts\RandomSource;
use App\Support\Secrets\Keyring;

/**
 * Keys given by hand for one restore test (docs/design.md OPS-30, OPS-35): the sealed copies of the
 * backups' key and of the master key, typed at a terminal or read from a file, so the test proves the
 * copies kept off the premises and not only what the server holds. Either may be left out, and the
 * environment's is used for it. Nothing here is kept beyond the test.
 */
final readonly class RestoreKeys
{
    /**
     * @param  ?BackupKeys  $backup  The backups' keys given; null for the environment's.
     * @param  ?Keyring  $master  The master keys given; null for the environment's.
     */
    public function __construct(
        public ?BackupKeys $backup,
        public ?Keyring $master,
    ) {}

    /**
     * The keys from their environment forms, each list comma-separated, the first of each the current one.
     *
     * @param  ?string  $backupKeys  The backup keys; null or blank for none given.
     * @param  ?string  $masterKeys  The master keys; null or blank for none given.
     * @param  RandomSource  $random  The keyring's random source, which a test that only decrypts never asks.
     *
     * @throws \InvalidArgumentException When a key is not in its form or a version repeats. The message
     *                                   never repeats a key.
     */
    public static function fromText(#[\SensitiveParameter] ?string $backupKeys, #[\SensitiveParameter] ?string $masterKeys, RandomSource $random): self
    {
        try {
            $backup = BackupKey::listFromText($backupKeys);
            $master = trim($masterKeys ?? '') === '' ? null : explode(',', trim((string) $masterKeys), 2);

            return new self(
                $backup === [] ? null : new BackupKeys($backup[0], array_slice($backup, 1)),
                $master === null ? null : Keyring::fromText($master[0], $master[1] ?? null, $random),
            );
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('The keys given are comma-separated lists of keys, each written <version>:<64 hexadecimal digits>, no version given twice.');
        }
    }

    /**
     * Whether nothing was given.
     */
    public function isEmpty(): bool
    {
        return $this->backup === null && $this->master === null;
    }
}
