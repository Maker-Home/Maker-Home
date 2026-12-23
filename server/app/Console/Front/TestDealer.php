<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The classes of the integration suite dealt out across runs that go beside each other, so that the runs
 * end together (docs/codingStandards.md, How tests are run).
 *
 * The unit of dealing is a class, or, for a class whose tests run apart ({@see testsRunAlone()}), each of its
 * tests. A class weighs what its chosen tests took in the last run, as the timing record holds it, and a test
 * dealt apart what it took; a test the record does not hold weighs the record's mean for a test. Without a
 * record a class weighs the number of its chosen tests, and a test dealt apart one. The heaviest unit goes
 * first, each to the run that weighs least so far, which leaves the runs within one unit of each other. The
 * same dealing cuts the suite into slices for several machines to run beside each other ({@see shard()}).
 */
final readonly class TestDealer
{
    /** The mark of a class in the group `slow`, as its file carries it above the class. */
    private const string SLOW = "#[Group('slow')]";

    /** The line that declares a test class. */
    private const string DECLARATION = '/^\s*(?:(?:final|abstract|readonly)\s+)*class\s+\w+/m';

    /**
     * Deal the classes out.
     *
     * @param  array<string, list<string>>  $tests  Each class's file, from the server's folder, to its chosen
     *                                              tests as `Class::method`.
     * @param  TestTimings  $timings  The timing record; empty where there is none.
     * @param  int  $runs  How many runs at most; a run is never left without a unit.
     * @param  array<string, list<string>>  $apart  Each class's file to the methods whose tests are dealt one by
     *                                              one ({@see testsRunAlone()}); a class is dealt so only where
     *                                              every one of its chosen tests is among them.
     * @return list<list<string>> Each run's units, in order: a file, for a class run whole, or `file::method`,
     *                            for a test dealt apart; every chosen test in exactly one run.
     */
    public static function deal(array $tests, TestTimings $timings, int $runs, array $apart = []): array
    {
        if ($tests === []) {
            return [];
        }
        $weights = self::weigh($tests, $timings, $apart);

        return self::place($weights, max(1, min($runs, count($weights))));
    }

    /**
     * One of several slices of the classes, for machines that each run one: the units dealt into `$of`
     * slices as {@see deal()} deals them into runs, each weighing its number of chosen tests. The machines
     * share no timing record, so no record weighs a slice: the same classes always give the same slices on
     * every machine, every chosen test is in exactly one slice, and a slice may be empty.
     *
     * @param  array<string, list<string>>  $tests  As {@see deal()} takes them.
     * @param  int  $number  Which slice, from 1 to `$of`.
     * @param  int  $of  How many slices.
     * @param  array<string, list<string>>  $apart  As {@see deal()} takes them.
     * @return array<string, list<string>> The slice's part of `$tests`, in its order: a class dealt whole with all
     *                                     its chosen tests, and of a class dealt by its tests those dealt to the slice.
     */
    public static function shard(array $tests, int $number, int $of, array $apart = []): array
    {
        if ($tests === []) {
            return [];
        }
        $units = array_flip(self::place(self::weigh($tests, TestTimings::none(), $apart), max(1, $of))[$number - 1] ?? []);
        $slice = [];
        foreach ($tests as $file => $methods) {
            foreach (array_values(array_unique($methods)) as $method) {
                if (isset($units[$file]) || isset($units[$file.'::'.substr((string) strrchr($method, ':'), 1)])) {
                    $slice[$file][] = $method;
                }
            }
        }

        return $slice;
    }

    /**
     * Each unit's weight, the heaviest first, and units of one weight by name.
     *
     * @param  array<string, list<string>>  $tests  As {@see deal()} takes them.
     * @param  TestTimings  $timings  The timing record; empty where there is none.
     * @param  array<string, list<string>>  $apart  As {@see deal()} takes them.
     * @return array<string, float> Each unit, a file or `file::method`, to its weight.
     */
    private static function weigh(array $tests, TestTimings $timings, array $apart): array
    {
        $seconds = $timings->byMethod();
        $mean = $seconds === [] ? 1.0 : array_sum($seconds) / count($seconds);
        $weights = [];
        foreach ($tests as $file => $methods) {
            $methods = array_values(array_unique($methods));
            $names = array_map(static fn (string $method): string => substr((string) strrchr($method, ':'), 1), $methods);
            if ($names !== [] && array_diff($names, $apart[$file] ?? []) === []) {
                foreach ($methods as $place => $method) {
                    $weights[$file.'::'.$names[$place]] = $seconds === [] ? 1.0 : ($seconds[$method] ?? $mean);
                }

                continue;
            }
            $weights[$file] = $seconds === []
                ? (float) max(1, count($methods))
                : array_sum(array_map(static fn (string $method): float => $seconds[$method] ?? $mean, $methods));
        }
        uksort($weights, static fn (string $one, string $other): int => [$weights[$other], $one] <=> [$weights[$one], $other]);

        return $weights;
    }

    /**
     * The units placed into a number of runs: each, in the order given, to the run that weighs least so far.
     *
     * @param  array<string, float>  $weights  Each unit to its weight, in the order to place them.
     * @param  int<1, max>  $count  How many runs.
     * @return list<list<string>> Each run's units, sorted.
     */
    private static function place(array $weights, int $count): array
    {
        $dealt = array_fill(0, $count, []);
        $held = array_fill(0, $count, 0.0);
        foreach ($weights as $unit => $weight) {
            $lightest = (int) array_keys($held, min($held), true)[0];
            $dealt[$lightest][] = (string) $unit;
            $held[$lightest] += $weight;
        }

        return array_map(static function (array $units): array {
            sort($units);

            return $units;
        }, $dealt);
    }

    /**
     * Whether a test class is in the group `slow`: its own mark, above its declaration. A test method marked
     * slow leaves its class out of the group, and the class is run, and dealt, whole.
     *
     * @param  string  $source  The class's file, as written.
     */
    public static function isSlow(string $source): bool
    {
        if (preg_match(self::DECLARATION, $source, $declaration, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }

        return str_contains(substr($source, 0, $declaration[0][1]), self::SLOW);
    }

    /**
     * The tests of a slow class that are each run, or dealt, apart, by their methods' names: every `test_`
     * method of a class that has two or more and where no test depends on another, since a test that depends
     * on another is given what the other returned only in the same run. None for any other session, which is
     * run whole. `mh test rules` runs each such test as a run of its own, and the integration suite's runs
     * deal each as a unit of its own.
     *
     * @param  string  $source  The class's file, as written.
     * @return list<string>
     */
    public static function testsRunAlone(string $source): array
    {
        if (! self::isSlow($source) || str_contains($source, '#[Depends')) {
            return [];
        }
        preg_match_all('/^\s*public function (test_\w+)\(/m', $source, $matches);

        return count($matches[1]) < 2 ? [] : $matches[1];
    }
}
