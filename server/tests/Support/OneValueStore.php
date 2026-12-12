<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\Settings\ReencryptableStore;
use App\Support\Settings\StoredSecret;

/**
 * A re-encryptable store narrowed to the values a test made, so a run of `mh oneoff reencrypt-secrets`
 * in a test is not stopped by what other tests left encrypted under keys of their own.
 */
final readonly class OneValueStore implements ReencryptableStore
{
    /**
     * @param  ReencryptableStore  $store  The store.
     * @param  list<string>  $ids  The values kept, as the store names them.
     */
    public function __construct(private ReencryptableStore $store, private array $ids) {}

    /**
     * The store's name.
     */
    #[\Override]
    public function name(): string
    {
        return $this->store->name();
    }

    /**
     * The values kept, those under an old key.
     *
     * @return \Generator<int, StoredSecret>
     */
    #[\Override]
    public function listUnderOldKeys(): \Generator
    {
        foreach ($this->store->listUnderOldKeys() as $secret) {
            if (in_array($secret->id, $this->ids, true)) {
                yield $secret;
            }
        }
    }

    /**
     * As the store.
     *
     * @return list<string>
     */
    #[\Override]
    public function listColumns(): array
    {
        return $this->store->listColumns();
    }

    /**
     * As the store.
     */
    #[\Override]
    public function canReencrypt(): bool
    {
        return $this->store->canReencrypt();
    }

    /**
     * As the store.
     *
     * @param  StoredSecret  $secret  The value.
     */
    #[\Override]
    public function reencrypt(StoredSecret $secret): bool
    {
        return $this->store->reencrypt($secret);
    }
}
