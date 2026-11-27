<?php

declare(strict_types=1);

namespace Tests\Unit\Money;

use App\Support\Memberships\Money;
use App\Support\Money\Allocation;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * What holds of every allocation (docs/codingStandards.md, Database and data), over 2,000 cases drawn from a
 * fixed seed and the edges: the parts add up to the amount, or to the limits of the parts with weight where
 * those are less; no part is below its rounded-down share held to its limit, or above its limit (one unit
 * above its rounded-down share where none is stated); a part of no weight is given nothing; and the same
 * parts written in another order are given the same. A failure names its case.
 */
final class AllocationPropertyTest extends TestCase
{
    /** The seed the cases are drawn from, fixed so that every run draws the same. */
    private const int SEED = 4217;

    /** How many cases are drawn. */
    private const int CASES = 2000;

    /** The currency of every amount here. */
    private const string CURRENCY = 'USD';

    public function test_every_allocation_adds_up_and_keeps_each_part_within_its_bounds(): void
    {
        $randomizer = new Randomizer(new Mt19937(self::SEED));
        $cases = self::edges();
        for ($drawn = 0; $drawn < self::CASES; $drawn++) {
            $cases[] = self::drawn($randomizer);
        }

        foreach ($cases as $case) {
            $this->holds($case, $randomizer);
        }
    }

    /**
     * Check every property of one case.
     *
     * @param  array{amount: int, weights: array<array-key, int>, order: list<array-key>, limits: ?array<array-key, int>}  $case  The case.
     * @param  Randomizer  $randomizer  What reorders the parts.
     */
    private function holds(array $case, Randomizer $randomizer): void
    {
        $named = 'Case: '.json_encode($case, JSON_THROW_ON_ERROR);
        $shares = $this->shares(Allocation::of(new Money($case['amount'], self::CURRENCY), $case['weights'], $case['order'], $case['limits']));
        $total = array_sum($case['weights']);
        $reach = 0;
        foreach ($case['weights'] as $key => $weight) {
            $floor = $total === 0 ? 0 : intdiv($case['amount'] * $weight, $total);
            $limit = $weight === 0 ? 0 : ($case['limits'] === null ? $floor + 1 : $case['limits'][$key]);
            $reach += $limit;
            $this->assertGreaterThanOrEqual(min($floor, $limit), $shares[$key], "{$named}; part {$key} is below its rounded-down share.");
            $this->assertLessThanOrEqual($limit, $shares[$key], "{$named}; part {$key} is above its limit.");
        }
        $this->assertSame(min($case['amount'], $reach), array_sum($shares), "{$named}; the parts do not add up.");

        $keys = array_keys($case['weights']);
        $reordered = [];
        foreach ($randomizer->shuffleArray($keys) as $key) {
            $reordered[$key] = $case['weights'][$key];
        }
        $again = $this->shares(Allocation::of(new Money($case['amount'], self::CURRENCY), $reordered, $case['order'], $case['limits']));
        foreach ($keys as $key) {
            $this->assertSame($shares[$key], $again[$key], "{$named}; part {$key} is given another share when the parts are written in another order.");
        }
    }

    /**
     * The cases at the edges: nothing, one unit, one part, the largest amount, parts of no weight, limits of
     * nothing, limits less than the amount, and a rounded-down share above its limit.
     *
     * @return list<array{amount: int, weights: array<array-key, int>, order: list<array-key>, limits: ?array<array-key, int>}>
     */
    private static function edges(): array
    {
        $largest = Money::LARGEST;

        return [
            ['amount' => 0, 'weights' => [1 => 1, 2 => 2], 'order' => [1, 2], 'limits' => null],
            ['amount' => 0, 'weights' => [1 => 0], 'order' => [1], 'limits' => [1 => 0]],
            ['amount' => 1, 'weights' => [1 => 1, 2 => 1, 3 => 1], 'order' => [2, 3, 1], 'limits' => null],
            ['amount' => 1, 'weights' => [5 => 1], 'order' => [5], 'limits' => null],
            ['amount' => $largest, 'weights' => [5 => 1], 'order' => [5], 'limits' => [5 => $largest]],
            ['amount' => $largest, 'weights' => [1 => $largest, 2 => $largest, 3 => 1], 'order' => [3, 2, 1], 'limits' => null],
            ['amount' => $largest, 'weights' => [1 => $largest, 2 => 1], 'order' => [2, 1], 'limits' => [1 => $largest, 2 => 1]],
            ['amount' => 7, 'weights' => [1 => 0, 2 => 0, 3 => 1], 'order' => [1, 2, 3], 'limits' => null],
            ['amount' => 7, 'weights' => [1 => 0, 2 => 3], 'order' => [1, 2], 'limits' => [1 => 100, 2 => 100]],
            ['amount' => 7, 'weights' => [1 => 1, 2 => 1], 'order' => [1, 2], 'limits' => [1 => 0, 2 => 0]],
            ['amount' => 100, 'weights' => [1 => 3, 2 => 1], 'order' => [2, 1], 'limits' => [1 => 10, 2 => 20]],
            ['amount' => 100, 'weights' => [1 => 1, 2 => 1], 'order' => [2, 1], 'limits' => [1 => 1, 2 => 1000]],
            ['amount' => 99, 'weights' => ['b' => 1, 'a' => 1, 'c' => 1, 'd' => 1], 'order' => ['d', 'c', 'b', 'a'], 'limits' => null],
        ];
    }

    /**
     * One case drawn: one to eight parts with keys of either type, weights that are often equal or nothing,
     * an amount up to the largest, and limits stated in half the cases.
     *
     * @param  Randomizer  $randomizer  The draw.
     * @return array{amount: int, weights: array<array-key, int>, order: list<array-key>, limits: ?array<array-key, int>}
     */
    private static function drawn(Randomizer $randomizer): array
    {
        $count = $randomizer->getInt(1, 8);
        $heaviest = [1, 10, 100, Money::LARGEST][$randomizer->getInt(0, 3)];
        $weights = [];
        while (count($weights) < $count) {
            $key = $randomizer->getInt(0, 1) === 0 ? $randomizer->getInt(0, 999) : 'part'.$randomizer->getInt(0, 999);
            $weights[$key] = $randomizer->getInt(0, 4) === 0 ? 0 : $randomizer->getInt(0, $heaviest);
        }
        $amount = max($weights) === 0 ? 0 : $randomizer->getInt(0, [1, 100, 10_000, Money::LARGEST][$randomizer->getInt(0, 3)]);
        $limits = null;
        if ($randomizer->getInt(0, 1) === 1) {
            $limits = [];
            foreach (array_keys($weights) as $key) {
                $limits[$key] = $randomizer->getInt(0, max(1, intdiv($amount * 2, $count)));
            }
        }

        return ['amount' => $amount, 'weights' => $weights, 'order' => $randomizer->shuffleArray(array_keys($weights)), 'limits' => $limits];
    }

    /**
     * The parts' amounts by key.
     *
     * @param  array<array-key, Money>  $parts  The parts.
     * @return array<array-key, int>
     */
    private function shares(array $parts): array
    {
        return array_map(static fn (Money $part): int => $part->amount, $parts);
    }
}
