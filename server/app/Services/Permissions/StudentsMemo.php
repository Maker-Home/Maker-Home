<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * Whether each person asked about is a student of a caller's person (docs/design.md EVT-1, PRM-15), for the
 * relationship `student`, kept only as long as that caller lives: one request, or one job. So the answers of
 * one request agree with each other, a grant that completes a person's course is answered with that person
 * as the caller reached them at the start of the call, and a change takes effect on the next request, as a
 * change of role does ({@see HoldingsMemo}).
 */
final class StudentsMemo
{
    /** @var \WeakMap<Caller, array<int, bool>> */
    private \WeakMap $kept;

    /** @var \WeakMap<Caller, array{0: ?Person}> The caller's person where they may have students, null where they have none, once asked. */
    private \WeakMap $instructors;

    /**
     * Start with nothing kept.
     */
    public function __construct()
    {
        $this->kept = new \WeakMap;
        $this->instructors = new \WeakMap;
    }

    /**
     * The caller's person where they may have students, asked once for the caller's life.
     *
     * @param  Caller  $caller  The caller.
     * @param  \Closure(): ?Person  $find  Finds them, or answers null for a caller who has no students.
     */
    public function instructor(Caller $caller, \Closure $find): ?Person
    {
        if (! isset($this->instructors[$caller])) {
            $this->instructors[$caller] = [$find()];
        }

        return $this->instructors[$caller][0];
    }

    /**
     * Of some people, those whose answer is not kept yet for the caller.
     *
     * @param  Caller  $caller  The caller.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int>
     */
    public function unknown(Caller $caller, array $personKeys): array
    {
        $kept = $this->kept[$caller] ?? [];

        return array_values(array_filter(array_unique($personKeys), static fn (int $key): bool => ! array_key_exists($key, $kept)));
    }

    /**
     * Keep the answers for some people: each one asked is a student where it is among those found.
     *
     * @param  Caller  $caller  The caller.
     * @param  list<int>  $asked  The people's row keys asked about.
     * @param  list<int>  $found  Those of them who are students.
     */
    public function keep(Caller $caller, array $asked, array $found): void
    {
        $kept = $this->kept[$caller] ?? [];
        foreach ($asked as $key) {
            $kept[$key] = in_array($key, $found, true);
        }
        $this->kept[$caller] = $kept;
    }

    /**
     * Of some people, those kept as students of the caller.
     *
     * @param  Caller  $caller  The caller.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int>
     */
    public function students(Caller $caller, array $personKeys): array
    {
        $kept = $this->kept[$caller] ?? [];

        return array_values(array_filter(array_unique($personKeys), static fn (int $key): bool => $kept[$key] ?? false));
    }
}
