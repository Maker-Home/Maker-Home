<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * What the test operation that renames a thing does on each try, and what each try found on the request
 * ({@see RenameThing}). A failure on a chosen try is a driver's failure with that SQLSTATE, thrown out of the
 * operation or inside a nested transaction.
 */
final class RunAgainScript
{
    /** @var array<int, string> The SQLSTATE thrown on each try that fails, by its number from 1. */
    public array $failures = [];

    /** Whether a failure is thrown inside a nested transaction rather than out of the operation itself. */
    public bool $nested = false;

    /** Whether each try calls a plugin through the guard, and with which action; null for none. */
    public ?string $pluginAction = null;

    /** Whether each try writes what a rollback keeps. */
    public bool $writeKept = false;

    /** Whether each try asks a count that waits for the transaction to end. */
    public bool $count = false;

    /** Whether the first try marks the request as withheld, failed and holding a person, before it fails. */
    public bool $marksFirst = false;

    /** Whether the last try answers a refusal in place of the thing. */
    public bool $refuses = false;

    /** Whether each try holds the thing's row for update, waiting at most this many milliseconds; null for no hold. */
    public ?int $holdsRowFor = null;

    /**
     * The row key of a second thing each try holds for update after the path's thing, once the partner holds
     * its own first: the session lock the try lets go to say it holds its first, the partner's it waits on, and
     * whether the second is held inside a nested transaction.
     * Null for none.
     *
     * @var ?array{row: int, mine: string, partner: string, nested: bool}
     */
    public ?array $holdsSecond = null;

    /** Whether each try deletes the thing in place of renaming it. */
    public bool $deletes = false;

    /** Whether each try leaves a count to write once the database commits, which throws a deadlock. */
    public bool $afterCommitFails = false;

    /**
     * Whether the first try changes the thing in place without writing it: its name, the original name its dirty
     * check compares with, whether it was just made, a relation added and the name of the twin it was resolved
     * with.
     */
    public bool $changesInPlace = false;

    /** How many times the lock of the `If-Match` check fails with a deadlock before it answers. */
    public int $lockFailures = 0;

    /** How many times the operation's code ran. */
    public int $runs = 0;

    /** How many counts were written. */
    public int $counted = 0;

    /** How many writes kept through a rollback were written. */
    public int $keptWrites = 0;

    /**
     * @var list<array{withheld: bool, failed: bool, people: int, name: string, kept: list<int>}> What each try
     *                                                                                            found as it began: the marks on the request, the thing's name as it reached the try, and what the
     *                                                                                            memo of the caller's courses gave it.
     */
    public array $seen = [];

    /**
     * @var list<array{original: string, relations: list<string>, twin: ?string, wasRecentlyCreated: bool}> What each
     *                                                                                                      try found of the thing's own state as it began.
     */
    public array $found = [];
}
