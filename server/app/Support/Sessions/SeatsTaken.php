<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Support\Api\RequestMemo;
use Closure;

/**
 * The registry of what takes a session's seats (docs/design.md EVT-6, EVT-43; decision 11 of the plan): each
 * later slice adds its counter here, registrations, held seats and offered seats, and the seats taken are
 * their sum, worked out when asked and never stored. Nothing takes a seat until a counter is added, so the
 * seats taken are none and the seats left are the limit. A counter that knows the pricing level of each seat
 * it counts, registrations and held seats, also counts them level by level, so a level's number is counted
 * as seats are, from the same registry; an offered seat has no level until it is taken.
 */
final class SeatsTaken
{
    /** @var array<string, Closure(list<int>): array<int, int>> Each counter, by its name. */
    private array $counters = [];

    /** @var array<string, int> The most statements each counter runs for any number of sessions, by its name. */
    private array $statements = [];

    /** @var array<string, Closure(list<int>): array<int, array<int, int>>> Each counter by level, by its name. */
    private array $levelCounters = [];

    /**
     * @param  RequestMemo  $memo  Keeps each counter's count of each session for a request that only reads, so the answer and the checks of registering count once.
     */
    public function __construct(private readonly RequestMemo $memo) {}

    /**
     * Add a counter.
     *
     * @param  string  $name  What it counts, such as `registrations`; once each.
     * @param  Closure(list<int>): array<int, int>  $counter  The seats it takes of some sessions, by their row
     *                                                        keys; a session it leaves out takes none.
     * @param  int  $statements  The most statements it runs for any number of sessions.
     *
     * @throws \LogicException When a counter of that name was added already.
     */
    public function add(string $name, Closure $counter, int $statements): void
    {
        if (isset($this->counters[$name])) {
            throw new \LogicException("The counter of seats {$name} is added once.");
        }
        $this->counters[$name] = $counter;
        $this->statements[$name] = $statements;
    }

    /**
     * Add a counter of the seats of each pricing level.
     *
     * @param  string  $name  What it counts, such as `registrations`; once each.
     * @param  Closure(list<int>): array<int, array<int, int>>  $counter  The seats it takes of some sessions,
     *                                                                    by their row keys, then by the
     *                                                                    levels' row keys; a session or a
     *                                                                    level it leaves out takes none.
     *
     * @throws \LogicException When a counter of that name was added already.
     */
    public function addByLevel(string $name, Closure $counter): void
    {
        if (isset($this->levelCounters[$name])) {
            throw new \LogicException("The counter of seats by level {$name} is added once.");
        }
        $this->levelCounters[$name] = $counter;
    }

    /**
     * The seats taken of each pricing level at some sessions: the sum of every counter's by level, never
     * below none.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @param  list<string>  $without  The counters left out, as a holder of an offered seat is counted without the waitlist's.
     * @return array<int, array<int, int>> By the sessions' row keys, every session given among them, then by the levels' row keys; a level none takes is left out.
     */
    public function ofLevels(array $sessionKeys, array $without = []): array
    {
        $taken = array_fill_keys($sessionKeys, []);
        $unique = array_keys($taken);
        foreach (array_diff_key($this->levelCounters, array_flip($without)) as $name => $counter) {
            foreach ($this->memo->many(self::class.'::levels::'.$name, $unique, $counter) as $key => $byLevel) {
                if (! isset($taken[$key])) {
                    continue;
                }
                foreach ($byLevel as $level => $count) {
                    $taken[$key][$level] = ($taken[$key][$level] ?? 0) + max(0, $count);
                }
            }
        }

        return $taken;
    }

    /**
     * The most statements {@see of()} runs for any number of sessions: the sum of every counter's.
     */
    public function statements(): int
    {
        return array_sum($this->statements);
    }

    /**
     * The seats taken of some sessions: the sum of every counter's, never below none.
     *
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, int> By row key, every session given among them.
     */
    public function of(array $sessionKeys): array
    {
        return $this->without([], $sessionKeys);
    }

    /**
     * The seats taken of some sessions, leaving some counters out: what a holder of an offered seat is
     * counted against, where the seats the waitlist asks are not theirs to count.
     *
     * @param  list<string>  $names  The counters left out.
     * @param  list<int>  $sessionKeys  The sessions' row keys.
     * @return array<int, int> By row key, every session given among them.
     */
    public function without(array $names, array $sessionKeys): array
    {
        $taken = array_fill_keys($sessionKeys, 0);
        $unique = array_keys($taken);
        foreach (array_diff_key($this->counters, array_flip($names)) as $name => $counter) {
            foreach ($this->memo->many(self::class.'::'.$name, $unique, $counter) as $key => $count) {
                if (isset($taken[$key])) {
                    $taken[$key] += max(0, $count);
                }
            }
        }

        return $taken;
    }
}
