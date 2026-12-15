<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Http\Middleware\KeepRequestMemo;
use Closure;

/**
 * What one read of the API has read, kept for that request alone so that a fact several steps of it ask
 * is read once (P6): who the caller's sign-in session is and when it was last used, a program, a session's
 * rules, a membership's facts, a person by public id. It is on only while an operation that reads and
 * changes nothing is answered ({@see KeepRequestMemo}), it is emptied when that
 * request ends, and it is emptied whenever a record is written, so a fact is never answered from before a
 * change. Outside such a request, a job, a command or an operation that writes, nothing is kept and every
 * question reads afresh. Nothing in it is stored.
 */
final class RequestMemo
{
    /** @var ?array<string, array<int|string, mixed>> What is kept, by area, then by key; null while off. */
    private ?array $kept = null;

    /** Whether the rollback under way is of a transaction that only read, which leaves what is kept. */
    private bool $rollingBackReads = false;

    /**
     * Start keeping, for one request that only reads.
     */
    public function begin(): void
    {
        $this->kept = [];
    }

    /**
     * Stop keeping, and forget everything kept: the request has been answered.
     */
    public function end(): void
    {
        $this->kept = null;
    }

    /**
     * Forget everything kept, and go on keeping: a record has been written.
     */
    public function forget(): void
    {
        if ($this->kept !== null) {
            $this->kept = [];
        }
    }

    /**
     * Forget everything kept, as {@see forget()} does, because a transaction was rolled back: what was read
     * inside it may not stand. A rollback {@see rollBackReads()} makes leaves it.
     */
    public function rolledBack(): void
    {
        if (! $this->rollingBackReads) {
            $this->forget();
        }
    }

    /**
     * Roll back a transaction that only read, keeping what is kept: one opened to hold a setting for a
     * single read, such as a count's time limit, which writes nothing, so nothing read in the request
     * before it or inside it is undone.
     *
     * @param  Closure(): void  $rollBack  Rolls the transaction back.
     */
    public function rollBackReads(Closure $rollBack): void
    {
        $this->rollingBackReads = true;
        try {
            $rollBack();
        } finally {
            $this->rollingBackReads = false;
        }
    }

    /**
     * Do something that begins a savepoint and rolls it back, keeping what was kept before it began: a
     * rollback undoes nothing read before its savepoint, so those facts stand, while what was read or
     * written inside it may not, and is forgotten. An include of a read is asked so (IncludeReader).
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $savepoint  Begins the savepoint, does what is done under it and rolls it back.
     * @return TResult What it answers.
     */
    public function keepingWhatCameBefore(Closure $savepoint): mixed
    {
        $before = $this->kept;
        try {
            return $savepoint();
        } finally {
            if ($this->kept !== null && $before !== null) {
                $this->kept = $before;
            }
        }
    }

    /**
     * Whether a request that only reads is being answered, so that what is read is kept.
     */
    public function isOn(): bool
    {
        return $this->kept !== null;
    }

    /**
     * One fact, read by `$read` the first time it is asked in the request; read every time when off.
     *
     * @template TValue
     *
     * @param  string  $area  What the fact is, such as a class's name and the question.
     * @param  int|string  $key  Which one.
     * @param  Closure(): TValue  $read  Reads it.
     * @return TValue
     */
    public function one(string $area, int|string $key, Closure $read): mixed
    {
        if ($this->kept === null) {
            return $read();
        }
        if (array_key_exists($area, $this->kept) && array_key_exists($key, $this->kept[$area])) {
            /** @var TValue What was kept under the area is what its reader returns. */
            return $this->kept[$area][$key];
        }
        $value = $read();
        $this->kept[$area][$key] = $value;

        return $value;
    }

    /**
     * Facts of several keys: those not yet kept read by `$read` at once, the others as kept. A key the read
     * leaves out is kept as having nothing, and is left out of the answer again. The answer is in the order
     * of the keys given; without the memo it is what `$read` returns for all of them.
     *
     * @template TKey of int|string
     * @template TValue
     *
     * @param  string  $area  What the facts are.
     * @param  list<TKey>  $keys  Which, each once.
     * @param  Closure(list<TKey>): array<TKey, TValue>  $read  Reads those given, by key.
     * @return array<TKey, TValue>
     */
    public function many(string $area, array $keys, Closure $read): array
    {
        if ($this->kept === null) {
            return $read($keys);
        }
        $kept = $this->kept[$area] ?? [];
        $missing = array_values(array_filter($keys, static fn (int|string $key): bool => ! array_key_exists($key, $kept)));
        if ($missing !== []) {
            $read = $read($missing);
            foreach ($missing as $key) {
                $kept[$key] = array_key_exists($key, $read) ? [$read[$key]] : [];
            }
            $this->kept[$area] = $kept;
        }
        $answer = [];
        foreach ($keys as $key) {
            /** @var array{0?: TValue} $found What was kept under the area is what its reader returns, or nothing. */
            $found = $kept[$key];
            if ($found !== []) {
                $answer[$key] = $found[0];
            }
        }

        return $answer;
    }

    /**
     * Keep a fact the request has just written, so that a later question answers it without reading it
     * back, as {@see one()} reads it under the same area; nothing when off.
     *
     * @template TValue
     *
     * @param  string  $area  What the fact is.
     * @param  int|string  $key  Which one.
     * @param  TValue  $value  The fact as written, of the type the area's reader returns.
     */
    public function put(string $area, int|string $key, mixed $value): void
    {
        if ($this->kept !== null) {
            $this->kept[$area][$key] = $value;
        }
    }
}
