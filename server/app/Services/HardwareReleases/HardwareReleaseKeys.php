<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Contracts\RandomSource;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\Catalogue\HardwareType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\HardwareReleases\ReleaseDetails;
use App\Support\HardwareReleases\ReleaseStatement;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\Query\Builder;
use Psr\Log\LoggerInterface;

/**
 * The keys releases are signed with (docs/design.md HW-15, SEC-4, SEC-64), and the store they are kept in,
 * which is re-encryptable. Each type of hardware that takes releases has one Ed25519 pair of its own, used
 * for nothing else, so replacing one strands no other type. Its 32-byte seed is the one thing kept: one row
 * of a working table for each type, encrypted under the master key, so the nightly backup carries it and a
 * replacement of the master key encrypts it again and leaves it as it was. The pair is derived from the
 * seed at each signature (RFC 8032, 5.1.5), and the seed is in no log line, audit entry, job or error.
 *
 * A key is made by `mh hardware make-release-key` and by nothing else. Its public half is printed there, as
 * the PEM block each piece of the type installs by hand and never fetches; replacing the key means a visit
 * to every piece of that type.
 *
 * A key is read at each use and never kept in a process, so a replaced key is used at once.
 */
final readonly class HardwareReleaseKeys implements ReencryptableStore
{
    /** The purpose of the key each seed is encrypted under. */
    public const string PURPOSE_NAME = 'hardwareReleaseKey';

    /** The length of an Ed25519 seed, in bytes. */
    public const int SEED_BYTES = 32;

    /**
     * @param  WorkingStore  $working  The one way a working table is written.
     * @param  Keyring  $keyring  Seals each seed, opens it, and seals it again.
     * @param  RandomSource  $random  Where a new seed comes from.
     * @param  LoggerInterface  $log  Where a key made or replaced is noted, by its type and public half.
     */
    public function __construct(
        private WorkingStore $working,
        private Keyring $keyring,
        private RandomSource $random,
        private LoggerInterface $log,
    ) {}

    /**
     * The purpose each seed is encrypted for.
     */
    public static function purpose(): KeyPurpose
    {
        return new KeyPurpose(self::PURPOSE_NAME, 1);
    }

    /**
     * Whether a type has its key.
     *
     * @param  HardwareType  $type  A type that takes releases.
     *
     * @throws \LogicException When the type takes no releases.
     */
    public function exists(HardwareType $type): bool
    {
        self::getDetails($type);

        return $this->stored($type) !== null;
    }

    /**
     * Make a type's key where it has none. A key in place is left as it is, so two runs at once make one.
     *
     * @param  HardwareType  $type  A type that takes releases.
     * @return bool True where a key was made; false where the type had one already.
     *
     * @throws \LogicException When the type takes no releases.
     */
    public function make(HardwareType $type): bool
    {
        self::getDetails($type);
        $sealed = $this->keyring->encrypt(self::purpose(), $this->random->bytes(self::SEED_BYTES));

        $made = $this->working->write(WorkingTable::HardwareReleaseKeys, static fn (Builder $table): int => $table->insertOrIgnore(['hardware_type' => $type->value, 'encrypted_seed' => $sealed])) === 1;
        if ($made) {
            $this->noted('A release key was made.', $type);
        }

        return $made;
    }

    /**
     * Make a new key for a type in place of the one it has, or its first. Every piece of that type refuses
     * every release signed after it until the new public half is installed on it.
     *
     * @param  HardwareType  $type  A type that takes releases.
     *
     * @throws \LogicException When the type takes no releases.
     */
    public function replace(HardwareType $type): void
    {
        self::getDetails($type);
        $sealed = $this->keyring->encrypt(self::purpose(), $this->random->bytes(self::SEED_BYTES));
        $this->working->write(WorkingTable::HardwareReleaseKeys, static fn (Builder $table): int => $table->upsert(['hardware_type' => $type->value, 'encrypted_seed' => $sealed], ['hardware_type'], ['encrypted_seed']));
        $this->noted('A release key was replaced.', $type);
    }

    /**
     * A type's public half as the PEM block its pieces install: the key's 32 raw bytes in standard base64
     * under the type's label, each line ended by a line feed.
     *
     * @param  HardwareType  $type  A type that takes releases.
     * @return ?string The block; null where the type has no key.
     *
     * @throws \LogicException When the type takes no releases.
     * @throws UnreadableSecret When the seed does not decrypt with the keys this process holds.
     */
    public function publicKey(HardwareType $type): ?string
    {
        $label = self::getDetails($type)->publicKeyLabel;
        $pair = $this->pair($type);
        if ($pair === null) {
            return null;
        }
        $public = sodium_crypto_sign_publickey($pair);
        sodium_memzero($pair);

        return "-----BEGIN {$label}-----\n".chunk_split(base64_encode($public), 64, "\n")."-----END {$label}-----\n";
    }

    /**
     * Sign a statement with a type's key, over its body, and nothing else: the key signs only a statement
     * of its own type.
     *
     * @param  HardwareType  $type  A type that takes releases.
     * @param  ReleaseStatement  $statement  The statement, its first line the type's own.
     * @return ?string The whole statement, its signature's line last; null where the type has no key.
     *
     * @throws \LogicException When the type takes no releases, or the statement's first line is another type's.
     * @throws UnreadableSecret When the seed does not decrypt with the keys this process holds.
     */
    public function sign(HardwareType $type, ReleaseStatement $statement): ?string
    {
        if ($statement->firstLine !== self::getDetails($type)->statementFirstLine) {
            throw new \LogicException("A release key of the type {$type->value} signs only that type's statements.");
        }
        $pair = $this->pair($type);
        if ($pair === null) {
            return null;
        }
        $secret = sodium_crypto_sign_secretkey($pair);
        sodium_memzero($pair);
        $signature = sodium_crypto_sign_detached($statement->body(), $secret);
        sodium_memzero($secret);

        return $statement->signedWith($signature);
    }

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Hardware release signing keys';
    }

    /**
     * Each type's key where it is under keys other than the current ones, named by its type.
     *
     * @return list<StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): array
    {
        $old = [];
        foreach ($this->working->table(WorkingTable::HardwareReleaseKeys)->orderBy('hardware_type')->get(['hardware_type', 'encrypted_seed']) as $row) {
            if (is_string($row->encrypted_seed) && is_string($row->hardware_type) && $this->keyring->needsReencryption(self::purpose(), $row->encrypted_seed)) {
                $old[] = new StoredSecret($row->hardware_type, StoredSecret::keysOf($row->encrypted_seed));
            }
        }

        return $old;
    }

    /**
     * The column each seed is encrypted in.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return [WorkingTable::HardwareReleaseKeys->value.'.encrypted_seed'];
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
     * Encrypt one type's seed again under the current keys, read under its row's lock. The seed, and so the
     * pair, stays as it was.
     *
     * @param  StoredSecret  $secret  The seed, as {@see listUnderOldKeys()} named it.
     * @return bool False when it is under the current keys already, or is gone.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $stored = $this->working->table(WorkingTable::HardwareReleaseKeys)->where('hardware_type', $secret->id)->lockForUpdate()->value('encrypted_seed');
        if (! is_string($stored) || ! $this->keyring->needsReencryption(self::purpose(), $stored)) {
            return false;
        }
        $again = $this->keyring->encrypt(self::purpose(), $this->keyring->decrypt(self::purpose(), $stored));
        $this->working->write(WorkingTable::HardwareReleaseKeys, static fn (Builder $table): int => $table->where('hardware_type', $secret->id)->update(['encrypted_seed' => $again]));

        return true;
    }

    /**
     * A type's pair, derived from its seed: libsodium's 64-byte key pair, which the caller wipes once used.
     *
     * @param  HardwareType  $type  The type.
     * @return ?non-empty-string The pair; null where the type has no key.
     *
     * @throws UnreadableSecret When the seed does not decrypt with the keys this process holds.
     * @throws \LogicException When the seed is not 32 bytes, which nothing writes.
     */
    private function pair(HardwareType $type): ?string
    {
        $stored = $this->stored($type);
        if ($stored === null) {
            return null;
        }
        $seed = $this->keyring->decrypt(self::purpose(), $stored);
        if (strlen($seed) !== self::SEED_BYTES) {
            throw new \LogicException('A release key\'s seed is 32 bytes.');
        }
        $pair = sodium_crypto_sign_seed_keypair($seed);
        sodium_memzero($seed);

        return $pair;
    }

    /**
     * Note a key made or replaced in the log: the type and the public half in base64, never the seed.
     *
     * @param  string  $message  What happened.
     * @param  HardwareType  $type  The type.
     */
    private function noted(string $message, HardwareType $type): void
    {
        $pair = $this->pair($type);
        if ($pair === null) {
            return;
        }
        $public = sodium_crypto_sign_publickey($pair);
        sodium_memzero($pair);
        $this->log->info($message, ['hardwareType' => $type->value, 'publicKey' => base64_encode($public)]);
    }

    /**
     * A type's sealed seed, as it is kept; null where it has none.
     *
     * @param  HardwareType  $type  The type.
     */
    private function stored(HardwareType $type): ?string
    {
        $stored = $this->working->table(WorkingTable::HardwareReleaseKeys)->where('hardware_type', $type->value)->value('encrypted_seed');

        return is_string($stored) ? $stored : null;
    }

    /**
     * What a type says of its releases.
     *
     * @param  HardwareType  $type  The type.
     *
     * @throws \LogicException When the type takes no releases, so has no key.
     */
    private static function getDetails(HardwareType $type): ReleaseDetails
    {
        return $type->releases() ?? throw new \LogicException("Hardware of the type {$type->value} takes no releases, so it has no release key.");
    }
}
