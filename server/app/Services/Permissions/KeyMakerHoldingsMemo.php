<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Support\Permissions\PersonHoldings;

/**
 * What each working integration key's maker holds, read once for a request or a job (docs/design.md
 * PRM-12, R71): who the maker is now, where they were merged into another record, whether they are
 * suspended, and what their roles and certifications give. Every layer of one request that asks where a
 * key stands asks it here, whatever caller it was given, so the reads run once.
 *
 * It is kept by the key's row key, not by a caller, so it is emptied by hand: at the end of every request
 * and after every job, and whenever something it was read from changes in this process (a role or a
 * holding, as {@see HoldingsMemo} is forgotten; a key, a suspension or a person saved or deleted; a
 * transaction rolled back). It keeps records read, never an answer: whether the key is live is worked out
 * at each ask.
 */
final class KeyMakerHoldingsMemo
{
    /** @var array<int, ?PersonHoldings> By the key's row key; null where the maker is gone or suspended. */
    private array $kept = [];

    /**
     * Whether the maker of a key was read.
     *
     * @param  int  $keyId  The key's row key.
     */
    public function has(int $keyId): bool
    {
        return array_key_exists($keyId, $this->kept);
    }

    /**
     * What the maker of a key holds, as kept; null where the maker is gone or suspended, or was not read.
     *
     * @param  int  $keyId  The key's row key.
     */
    public function get(int $keyId): ?PersonHoldings
    {
        return $this->kept[$keyId] ?? null;
    }

    /**
     * Keep what the maker of a key holds.
     *
     * @param  int  $keyId  The key's row key.
     * @param  ?PersonHoldings  $holdings  What the maker holds; null where the maker is gone or suspended.
     */
    public function put(int $keyId, ?PersonHoldings $holdings): void
    {
        $this->kept[$keyId] = $holdings;
    }

    /**
     * Forget everything kept: the request or the job ended, or something it was read from changed.
     */
    public function forget(): void
    {
        $this->kept = [];
    }
}
