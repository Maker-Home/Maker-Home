<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Settings\ReencryptableStore;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\Query\Builder;

/**
 * What is kept of incoming calls, as a re-encryptable store (docs/design.md SEC-64, PAY-1, LOG-3): what a
 * receiver keeps of a call can name a payer or a saved method, so it is kept encrypted, and it is
 * encrypted again under the current keys so that a retired master key can leave the environment. Each is
 * named by its row's key; the table is working state, written through the working store, so no audit
 * entry is made. What is kept is cleared by the daily purge once its call is done with, so the walk meets
 * the calls still to be worked and those of the days they are kept.
 */
final readonly class IncomingWebhookBodies implements ReencryptableStore
{
    /** How many rows are read at a time. */
    private const int CHUNK = 500;

    /**
     * @param  WorkingStore  $working  The one way a working table is written.
     * @param  Keyring  $keyring  Says which keys made what is kept, and encrypts it again.
     */
    public function __construct(
        private WorkingStore $working,
        private Keyring $keyring,
    ) {}

    /**
     * What the store holds.
     */
    #[\Override]
    public function name(): string
    {
        return 'Kept incoming calls';
    }

    /**
     * What is kept under keys other than the current ones, by row, read a chunk of rows at a time.
     *
     * @return \Generator<int, StoredSecret>
     *
     * @throws UnreadableSecret When what is kept is not in the encrypted form.
     */
    #[\Override]
    public function underOldKeys(): \Generator
    {
        foreach ($this->working->table(WorkingTable::IncomingWebhooks)->whereNotNull('kept_body')->select(['id', 'kept_body'])->lazyById(self::CHUNK, 'id') as $row) {
            /** @var object{id: int|string, kept_body: string} $row */
            if ($this->keyring->needsReencryption(IncomingWebhookRows::purpose(), $row->kept_body)) {
                yield new StoredSecret((string) $row->id, StoredSecret::keysOf($row->kept_body));
            }
        }
    }

    /**
     * The column what is kept is encrypted in.
     *
     * @return list<string>
     */
    #[\Override]
    public function reaches(): array
    {
        return [WorkingTable::IncomingWebhooks->value.'.kept_body'];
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
     * Encrypt what is kept of one call again, read under its row's lock, so a purge that clears it
     * meanwhile is not undone.
     *
     * @param  StoredSecret  $secret  A row {@see underOldKeys()} named.
     * @return bool False when nothing of the call is kept now, or it is already under the current keys.
     *
     * @throws UnreadableSecret When it does not decrypt with the keys this process holds.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        $purpose = IncomingWebhookRows::purpose();
        $id = (int) $secret->id;
        $kept = $this->working->table(WorkingTable::IncomingWebhooks)->where('id', $id)->lockForUpdate()->value('kept_body');
        if (! is_string($kept) || ! $this->keyring->needsReencryption($purpose, $kept)) {
            return false;
        }
        $again = $this->keyring->encrypt($purpose, $this->keyring->decrypt($purpose, $kept));
        $this->working->write(WorkingTable::IncomingWebhooks, static fn (Builder $table): int => $table->where('id', $id)->update(['kept_body' => $again]));

        return true;
    }
}
