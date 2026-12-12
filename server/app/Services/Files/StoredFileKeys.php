<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Contracts\Settings\ReencryptableStore;
use App\Support\Settings\StoredSecret;

/**
 * The stored files' own keys as a re-encryptable store (docs/design.md SEC-64, SEC-4): each file kept
 * encrypted has a key of its own, kept under the keyring on its record and named by the file's id. A
 * replaced master key encrypts again only that key, through {@see StoredFiles} under the row's lock, and
 * the file itself is never rewritten.
 */
final readonly class StoredFileKeys implements ReencryptableStore
{
    /**
     * @param  StoredFiles  $files  The stored files.
     */
    public function __construct(private StoredFiles $files) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Stored file keys';
    }

    /**
     * The keys under old keys, a chunk of rows at a time.
     *
     * @return \Generator<int, StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): \Generator
    {
        yield from $this->files->keysUnderOldKeys();
    }

    /**
     * The stored files' encrypted column.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return ['stored_files.encrypted_key'];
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
     * Encrypt one file's key again. The caller is inside a transaction, with its actor set.
     *
     * @param  StoredSecret  $secret  A key {@see listUnderOldKeys()} named.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        return $this->files->reencryptKey($secret->id);
    }
}
