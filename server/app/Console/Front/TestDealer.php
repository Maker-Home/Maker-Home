<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The classes of the integration suite dealt out across runs that go beside each other, so that the runs
 * end together (docs/codingStandards.md, How tests are run).
 *
 * A class weighs what its chosen tests took in the last run, as the timing record holds it; a test the record
 * does not hold weighs the record's mean for a test. Without a record a class weighs the number of its chosen
 * tests. The heaviest class goes first, each to the run that weighs least so far, which leaves the runs within
 * one class of each other.
 */
final readonly class TestDealer
{
    /**
     * Deal the classes out.
     *
     * @param  array<string, list<string>>  $tests  Each class's file, from the server's folder, to its chosen
     *                                              tests as `Class::method`.
     * @param  TestTimings  $timings  The timing record; empty where there is none.
     * @param  int  $runs  How many runs at most; a run is never left without a class.
     * @return list<list<string>> Each run's files, in order by name; every file in exactly one run.
     */
    public static function deal(array $tests, TestTimings $timings, int $runs): array
    {
        if ($tests === []) {
            return [];
        }
        $seconds = $timings->byMethod();
        $mean = $seconds === [] ? 1.0 : array_sum($seconds) / count($seconds);
        $weights = [];
        foreach ($tests as $file => $methods) {
            $weights[$file] = $seconds === []
                ? (float) max(1, count($methods))
                : array_sum(array_map(static fn (string $method): float => $seconds[$method] ?? $mean, array_values(array_unique($methods))));
        }
        uksort($weights, static fn (string $one, string $other): int => [$weights[$other], $one] <=> [$weights[$one], $other]);
        $count = max(1, min($runs, count($weights)));
        $dealt = array_fill(0, $count, []);
        $held = array_fill(0, $count, 0.0);
        foreach ($weights as $file => $weight) {
            $lightest = (int) array_keys($held, min($held), true)[0];
            $dealt[$lightest][] = $file;
            $held[$lightest] += $weight;
        }

        return array_map(static function (array $files): array {
            sort($files);

            return $files;
        }, $dealt);
    }
}
