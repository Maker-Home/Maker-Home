<?php

declare(strict_types=1);

namespace Tests\Support\Ledger;

use App\Services\Ledger\Ledger;
use App\Services\Payments\PaymentMethods;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Events\Dispatcher;

/**
 * Watches the statements a test's writers send and keeps each place where a transaction takes the locks of
 * the ledger's one order ({@see Ledger}) out of that order: a payer's payment-methods lock, then the ledger
 * locks, then the rows of people, memberships and households. A fault is a lock of one step, not held yet,
 * asked after the transaction took a lock of a later step: a write that holds the later lock and waits for
 * the earlier one meets one that holds the earlier and waits for the later. A row is locked by a `select ...
 * for share`, `for update`, `for no key update` or `for key share` of its table, or by an `update` of it; a
 * row the same transaction inserted is left out, since no other transaction can see it to wait for it. A
 * named lock is asked by the statement that takes it for the transaction. Each transaction the system's
 * code opens is watched from its `begin` to its end. A transaction a test or a fixture opens around the
 * system's calls is not one: each transaction the code opens inside it is watched on its own, and so is
 * what runs in it between them.
 *
 * A savepoint is followed as the database follows it: a rollback to a savepoint lets go of every lock
 * taken since the savepoint was made, and only those, so the watch forgets them; a savepoint released
 * keeps its locks in the transaction around it, and the watch keeps them too, still ordered against what
 * comes after. Savepoints nest by depth, and a rollback of the whole transaction forgets everything.
 */
final class LedgerLockOrderWatch
{
    /** The tables whose rows come after the ledger's locks. */
    private const string ROWS = '(people|memberships|households)';

    /** The step of a payer's payment-methods lock. */
    private const int PAYMENT_METHODS = 1;

    /** The step of a payer's ledger lock. */
    private const int LEDGER = 2;

    /** The step of a row. */
    private const int ROW = 3;

    /** @var array<string, true> The named locks the transaction holds, by name. */
    private array $held = [];

    /** @var array<int, string> Where the transaction first took a lock of each step, by step. */
    private array $reached = [];

    /** @var array<string, array<int, true>> The rows the transaction inserted, by table and key. */
    private array $inserted = [];

    /** @var array<int, array{0: array<string, true>, 1: array<int, string>, 2: array<string, array<int, true>>}> What the transaction held as each level began, by the level begun. */
    private array $savepoints = [];

    /** @var list<string> Each lock asked out of the order, with where the later lock was taken. */
    private array $faults = [];

    /** How many ledger locks the work watched asked. */
    private int $asked = 0;

    /** The level of transactions a test or a fixture opened, inside which the code's own begin. */
    private int $base = 0;

    /** Whether it is watching. */
    private bool $watching = false;

    /**
     * Start watching the statements of every connection the events reach.
     *
     * @param  Dispatcher  $events  The application's events.
     */
    public function __construct(Dispatcher $events)
    {
        $events->listen(TransactionBeginning::class, function (TransactionBeginning $begun): void {
            $level = $begun->connection->transactionLevel();
            if (self::takingANamedLock()) {
                return;
            }
            if (! self::fromTheSystem()) {
                $this->base = $level;
                $this->reset();
            } elseif ($level === $this->base + 1) {
                $this->reset();
            }
            $this->savepoints = array_filter($this->savepoints, static fn (int $begun): bool => $begun < $level, ARRAY_FILTER_USE_KEY);
            $this->savepoints[$level] = [$this->held, $this->reached, $this->inserted];
        });
        foreach ([TransactionCommitted::class, TransactionRolledBack::class] as $ended) {
            $events->listen($ended, function (TransactionCommitted|TransactionRolledBack $ended): void {
                $level = $ended->connection->transactionLevel();
                if (self::takingANamedLock()) {
                    return;
                }
                if ($level <= $this->base) {
                    $this->base = min($this->base, $level);
                    $this->reset();
                } elseif ($ended instanceof TransactionRolledBack && isset($this->savepoints[$level + 1])) {
                    // Rolled back to the savepoint of the level above: the locks taken since it was made are let go.
                    [$this->held, $this->reached, $this->inserted] = $this->savepoints[$level + 1];
                }
                $this->savepoints = array_filter($this->savepoints, static fn (int $begun): bool => $begun <= $level, ARRAY_FILTER_USE_KEY);
            });
        }
        $events->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            if ($this->watching) {
                $this->seen($query->connection, $query->sql, $query->bindings);
            }
        });
    }

    /**
     * Watch the statements of the work and give each fault it made, which are then not kept among the
     * faults the watch started with: a test that makes one on purpose reads it here alone.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @return list<string> Each fault, naming where the lock was asked and where the later one was taken.
     */
    public function faultsOf(\Closure $work): array
    {
        [$before, $watching] = [$this->faults, $this->watching];
        $this->start();
        try {
            $work();
        } finally {
            $faults = $this->faults;
            $this->faults = $before;
            $this->watching = $watching;
        }

        return $faults;
    }

    /**
     * Watch every statement from now on, as the test base does for every test that uses the database; the
     * faults are read with {@see faults()}.
     */
    public function start(): void
    {
        $this->faults = [];
        $this->asked = 0;
        $this->base = 0;
        $this->savepoints = [];
        $this->reset();
        $this->watching = true;
    }

    /**
     * Forget the locks of the transaction that ended or is beginning.
     */
    private function reset(): void
    {
        $this->held = [];
        $this->reached = [];
        $this->inserted = [];
    }

    /**
     * Whether the transaction beginning or ending now is the one a named lock takes its lock in, which is
     * part of the transaction around it.
     */
    private static function takingANamedLock(): bool
    {
        // The named lock opens its transaction itself, a few frames above the listener.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) {
            if (str_ends_with($frame['file'] ?? '', '/app/Support/Database/PostgresNamedLock.php')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the transaction beginning now was opened by the system's own code, not by a test's or a
     * fixture's around it: a frame of the code beyond the connection's own classes.
     */
    private static function fromTheSystem(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? '';
            if (str_contains($file, '/app/') && ! str_contains($file, '/app/Support/Database/') && ! str_ends_with($file, '/app/Services/Audit/AuditedConnection.php')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each fault since the watch started.
     *
     * @return list<string>
     */
    public function faults(): array
    {
        return $this->faults;
    }

    /**
     * How many ledger locks the work watched asked, so a walk that saw none is told from one in order.
     */
    public function asked(): int
    {
        return $this->asked;
    }

    /**
     * Keep what one statement does to the order.
     *
     * @param  Connection  $connection  The connection it was sent on.
     * @param  string  $sql  The statement.
     * @param  array<int|string, mixed>  $bindings  Its values.
     */
    private function seen(Connection $connection, string $sql, array $bindings): void
    {
        if (! str_contains($sql, 'advisory_xact_lock') && ! str_contains($sql, '"people"') && ! str_contains($sql, '"memberships"') && ! str_contains($sql, '"households"')) {
            return;
        }
        if (preg_match('/pg_(try_)?advisory_xact_lock/i', $sql) === 1) {
            $name = $bindings[0] ?? null;
            $step = match (true) {
                ! is_string($name) => null,
                str_starts_with($name, substr(PaymentMethods::personLock(0), 0, -1)) => self::PAYMENT_METHODS,
                str_starts_with($name, substr(Ledger::payerLock(0), 0, -1)) => self::LEDGER,
                default => null,
            };
            if ($step === null || ! is_string($name)) {
                return;
            }
            if ($step === self::LEDGER) {
                $this->asked++;
            }
            if (! isset($this->held[$name])) {
                $this->taken($step, $name);
            }
            $this->held[$name] = true;

            return;
        }
        if (preg_match('/^\s*insert\s+into\s+"'.self::ROWS.'"/i', $sql, $table) === 1) {
            $key = $connection->getPdo()->lastInsertId($table[1].'_id_seq');
            if (is_string($key) && ctype_digit($key)) {
                $this->inserted[$table[1]][(int) $key] = true;
            }

            return;
        }
        $locks = preg_match('/\bfrom\s+"'.self::ROWS.'"[\s\S]*\bfor\s+(share|update|no key update|key share)\b/i', $sql, $table) === 1
            || preg_match('/^\s*update\s+"'.self::ROWS.'"/i', $sql, $table) === 1;
        if ($locks && ! $this->insertedHere($table[1], $sql, $bindings)) {
            $this->taken(self::ROW, $table[1].' row');
        }
    }

    /**
     * Keep a lock of a step, and a fault where a lock of a later step was taken before it.
     *
     * @param  int  $step  Its step.
     * @param  string  $name  What it is.
     */
    private function taken(int $step, string $name): void
    {
        foreach ($this->reached as $later => $at) {
            if ($later > $step) {
                $this->faults[] = "{$name} asked at ".self::place()." after a later lock was taken at {$at}";
                break;
            }
        }
        $this->reached[$step] ??= self::place();
    }

    /**
     * Whether a statement locks only rows the transaction inserted, by their keys.
     *
     * @param  string  $table  The table.
     * @param  string  $sql  The statement.
     * @param  array<int|string, mixed>  $bindings  Its values.
     */
    private function insertedHere(string $table, string $sql, array $bindings): bool
    {
        if (($this->inserted[$table] ?? []) === [] || preg_match('/\bwhere\s+(?:"\w+"\.)?"id"\s*(?:=\s*\?|in\s*\(\s*\?(?:\s*,\s*\?)*\s*\))/i', $sql, $where, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        $after = substr_count(substr($sql, $where[0][1]), '?');
        $keys = array_slice(array_values($bindings), -$after, null);
        $own = substr_count($where[0][0], '?');
        foreach (array_slice($keys, 0, $own) as $key) {
            if (! is_int($key) || ! isset($this->inserted[$table][$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Where the statement was sent from: the frames of the application's own code, innermost first.
     */
    private static function place(): string
    {
        $frames = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? '';
            if (str_contains($file, '/app/') && ! str_contains($file, '/app/Support/Database/')) {
                $frames[] = basename($file).':'.($frame['line'] ?? 0);
            }
            if (count($frames) === 4) {
                break;
            }
        }

        return implode(' < ', $frames);
    }
}
