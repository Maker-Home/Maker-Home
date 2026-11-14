<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Contracts\Settings\ReencryptableStore;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A column of values encrypted under the master key whose part has not yet said how they are encrypted
 * again (docs/design.md SEC-64). It only counts: it reads the column and names each value still under an
 * old key, so `mh oneoff reencrypt-secrets` reports it and refuses to call the job done, and a retired key
 * is not taken out of the environment while anything still needs it. It never writes.
 */
final readonly class EncryptedColumnCensus implements ReencryptableStore
{
    /** How many rows are read at a time. */
    private const int CHUNK = 500;

    /**
     * @param  string  $name  What the column holds, for the operator.
     * @param  string  $table  The table.
     * @param  string  $idColumn  The column that names a row.
     * @param  string  $column  The encrypted column.
     * @param  KeyPurpose  $purpose  The purpose its values are encrypted for.
     * @param  Keyring  $keyring  Says which keys made a value.
     * @param  ConnectionResolverInterface  $connections  The database.
     */
    public function __construct(
        private string $name,
        private string $table,
        private string $idColumn,
        private string $column,
        private KeyPurpose $purpose,
        private Keyring $keyring,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * What the column holds.
     */
    #[\Override]
    public function name(): string
    {
        return $this->name;
    }

    /**
     * The values under keys other than the current ones, in the order of their rows, read a chunk of rows
     * at a time.
     *
     * @return \Generator<int, StoredSecret>
     *
     * @throws UnreadableSecret When a value is not in the encrypted form.
     */
    #[\Override]
    public function underOldKeys(): \Generator
    {
        $rows = $this->connections->connection()->table($this->table)->whereNotNull($this->column)->select([$this->idColumn, $this->column])->lazyById(self::CHUNK, $this->idColumn);
        foreach ($rows as $row) {
            /** @var object $row */
            $stored = (string) $row->{$this->column};
            if ($this->keyring->needsReencryption($this->purpose, $stored)) {
                yield new StoredSecret((string) $row->{$this->idColumn}, StoredSecret::keysOf($stored));
            }
        }
    }

    /**
     * The column it counts.
     *
     * @return list<string>
     */
    #[\Override]
    public function reaches(): array
    {
        return [$this->table.'.'.$this->column];
    }

    /**
     * It cannot: its part has not said how.
     */
    #[\Override]
    public function canReencrypt(): bool
    {
        return false;
    }

    /**
     * Never: its part has not said how.
     *
     * @param  StoredSecret  $secret  A value it named.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        throw new \LogicException("{$this->name} cannot be encrypted again by this command yet.");
    }
}
