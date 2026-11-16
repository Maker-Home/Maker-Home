<?php

declare(strict_types=1);

namespace App\Support\Settings;

/**
 * What one walk of the re-encryptable stores found under old keys (docs/design.md SEC-64), held as counts
 * and never as the values: how many each store keeps under each set of keys, split into the values a
 * store can encrypt again and those it can only count, and the first few of each by name, for a table an
 * operator can read; how many name a master key the walking process does not hold, by its version,
 * which nothing in that process can read; and the values not in the encrypted form at all, by their store
 * and id, the first few named. So a walk over any number of values holds a few rows.
 */
final class ReencryptionSurvey
{
    /** @var array<string, array<string, int>> Values a store can encrypt again, by store name and then by the keys that made them. */
    private array $covered = [];

    /** @var array<string, array<string, int>> Values a store can only count, by store name and then by the keys that made them. */
    private array $uncovered = [];

    /** @var list<list<string>> The first covered values, as store, value and keys. */
    private array $coveredRows = [];

    /** @var list<list<string>> The first uncovered values, as store, value and keys. */
    private array $uncoveredRows = [];

    /** @var array<int, int> How many values name a master key the process does not hold, by its version. */
    private array $notHeld = [];

    /** @var list<list<string>> The first values not in the encrypted form, as store, value and why. */
    private array $damaged = [];

    /** How many values are not in the encrypted form. */
    private int $damagedCount = 0;

    /**
     * @param  int  $listed  How many values of each type are named one by one; past it they are counted only.
     */
    public function __construct(private readonly int $listed) {}

    /**
     * Count one value.
     *
     * @param  string  $store  The store's name.
     * @param  bool  $covered  Whether the store can encrypt it again.
     * @param  StoredSecret  $secret  The value.
     */
    public function add(string $store, bool $covered, StoredSecret $secret): void
    {
        if ($covered) {
            $this->covered[$store][$secret->keys] = ($this->covered[$store][$secret->keys] ?? 0) + 1;
            if (count($this->coveredRows) < $this->listed) {
                $this->coveredRows[] = [$store, $secret->id, $secret->keys];
            }

            return;
        }
        $this->uncovered[$store][$secret->keys] = ($this->uncovered[$store][$secret->keys] ?? 0) + 1;
        if (count($this->uncoveredRows) < $this->listed) {
            $this->uncoveredRows[] = [$store, $secret->id, $secret->keys];
        }
    }

    /**
     * Count one value that names a master key the walking process does not hold. It is counted by
     * {@see add()} as well.
     *
     * @param  int  $masterVersion  The version it names.
     */
    public function addNotHeld(int $masterVersion): void
    {
        $this->notHeld[$masterVersion] = ($this->notHeld[$masterVersion] ?? 0) + 1;
    }

    /**
     * Note one value that is not in the encrypted form, so no key can read it. It is counted by
     * {@see add()} as well.
     *
     * @param  string  $store  The store's name.
     * @param  string  $id  The value, as the store names it.
     * @param  string  $why  What is wrong with it.
     */
    public function addDamaged(string $store, string $id, string $why): void
    {
        $this->damagedCount++;
        if (count($this->damaged) < $this->listed) {
            $this->damaged[] = [$store, $id, $why];
        }
    }

    /**
     * How many values are not in the encrypted form.
     */
    public function damagedCount(): int
    {
        return $this->damagedCount;
    }

    /**
     * The first values not in the encrypted form, as store, value and why.
     *
     * @return list<list<string>>
     */
    public function damaged(): array
    {
        return $this->damaged;
    }

    /**
     * How many values name a master key the process does not hold, by its version, in ascending order.
     *
     * @return array<int, int>
     */
    public function notHeld(): array
    {
        $counts = $this->notHeld;
        ksort($counts);

        return $counts;
    }

    /**
     * How many values the stores can encrypt again.
     */
    public function coveredCount(): int
    {
        return self::total($this->covered);
    }

    /**
     * How many values the stores can only count.
     */
    public function uncoveredCount(): int
    {
        return self::total($this->uncovered);
    }

    /**
     * The covered values as a table: one row a value while they are few enough to name, otherwise one row
     * for each store and set of keys with its count.
     *
     * @return array{0: list<string>, 1: list<list<string>>} The headers and the rows.
     */
    public function coveredTable(): array
    {
        return self::table($this->covered, $this->coveredRows, $this->listed);
    }

    /**
     * The uncovered values as a table, as {@see coveredTable()} gives the covered ones.
     *
     * @return array{0: list<string>, 1: list<list<string>>} The headers and the rows.
     */
    public function uncoveredTable(): array
    {
        return self::table($this->uncovered, $this->uncoveredRows, $this->listed);
    }

    /**
     * Whether the covered values are too many to name one by one.
     */
    public function coveredCounted(): bool
    {
        return $this->coveredCount() > $this->listed;
    }

    /**
     * The sum of a set of counts.
     *
     * @param  array<string, array<string, int>>  $counts  By store and keys.
     */
    private static function total(array $counts): int
    {
        return array_sum(array_map(static fn (array $byKeys): int => array_sum($byKeys), $counts));
    }

    /**
     * A table of values, named or counted.
     *
     * @param  array<string, array<string, int>>  $counts  By store and keys.
     * @param  list<list<string>>  $rows  The values named.
     * @param  int  $listed  How many may be named.
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private static function table(array $counts, array $rows, int $listed): array
    {
        if (self::total($counts) <= $listed) {
            return [['Store', 'Value', 'Encrypted under'], $rows];
        }
        $counted = [];
        foreach ($counts as $store => $byKeys) {
            foreach ($byKeys as $keys => $count) {
                $counted[] = [(string) $store, (string) $count, (string) $keys];
            }
        }

        return [['Store', 'Values', 'Encrypted under'], $counted];
    }
}
