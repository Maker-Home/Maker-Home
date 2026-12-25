<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Models\People\Person;
use App\Support\Api\Caller;
use Closure;

/**
 * The person records the permission function reads to answer for a caller: the caller's own person, and
 * each person a record is about, read once for each caller and kept only as long as that caller lives: one
 * request, or one job (SEC-48). So a list costs the same statements however many records of
 * one person it holds, and a try that is run again, which is given a new caller, reads them afresh. It
 * keeps records, never an answer about what is allowed: the relationships between two people are read
 * each time from the households and the guardianships. Every save or delete of a person in this process
 * forgets everything kept, so a write that changes a person and then answers reads the change.
 */
final class PeopleMemo
{
    /** @var \WeakMap<Caller, array{0: ?Person}> The caller's person, null where none stands, once asked. */
    private \WeakMap $callers;

    /** @var \WeakMap<Caller, array<int, ?Person>> By the caller, then the person's row key; null where none is on record. */
    private \WeakMap $byKey;

    /**
     * Start with nothing kept.
     */
    public function __construct()
    {
        $this->callers = new \WeakMap;
        $this->byKey = new \WeakMap;
    }

    /**
     * The caller's own person, found by `$find` the first time for the caller.
     *
     * @param  Caller  $caller  The caller.
     * @param  Closure(): ?Person  $find  Finds them, or answers null where no person stands for the caller.
     */
    public function caller(Caller $caller, Closure $find): ?Person
    {
        if (! isset($this->callers[$caller])) {
            $this->callers[$caller] = [$find()];
        }

        return $this->callers[$caller][0];
    }

    /**
     * A person by row key, found by `$find` the first time for the caller.
     *
     * @param  Caller  $caller  The caller.
     * @param  int  $key  The person's row key.
     * @param  Closure(): ?Person  $find  Finds them, or answers null where none is on record.
     */
    public function person(Caller $caller, int $key, Closure $find): ?Person
    {
        $kept = $this->byKey[$caller] ?? [];
        if (! array_key_exists($key, $kept)) {
            $kept[$key] = $find();
            $this->byKey[$caller] = $kept;
        }

        return $kept[$key];
    }

    /**
     * Keep people a caller's records are about, read already for a page, so the questions asked of each record
     * read none of them again. A person kept already stays as kept.
     *
     * @param  Caller  $caller  The caller.
     * @param  list<Person>  $people  The people, as read.
     */
    public function keep(Caller $caller, array $people): void
    {
        $kept = $this->byKey[$caller] ?? [];
        foreach ($people as $person) {
            $kept[$person->id] ??= $person;
        }
        $this->byKey[$caller] = $kept;
    }

    /**
     * Forget everything kept: a person has been saved or deleted.
     */
    public function forget(): void
    {
        $this->callers = new \WeakMap;
        $this->byKey = new \WeakMap;
    }
}
