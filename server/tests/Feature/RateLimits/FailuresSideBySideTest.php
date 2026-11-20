<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\RateLimitClass;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\RateLimits\FailureSamples\ConcurrentFailureCaller;
use Tests\Support\RateLimits\LimiterStore;

/**
 * Calls of one source sent side by side, each in a process of its own, released together from a gate
 * (docs/design.md SEC-7): of calls that will all fail, no more reach their operation than the class's
 * failure number, however many are in flight, and the rest are answered over the limit; and successes
 * side by side leave nothing counted against the source.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class FailuresSideBySideTest extends RateLimitsTestCase
{
    public function test_of_calls_that_will_all_fail_sent_together_no_more_than_the_number_reach_their_operation(): void
    {
        $this->stopTheClock();
        LimiterStore::use($this->app, 'database');
        $address = $this->ownAddress();

        [$inside, $statuses] = $this->together($address, 3, 8, true);

        $this->assertLessThanOrEqual(3, $inside, 'More calls reached their operation than the failure number.');
        $this->assertSame($inside, count(array_filter($statuses, static fn (int $status): bool => $status === 422)));
        $this->assertSame(8 - $inside, count(array_filter($statuses, static fn (int $status): bool => $status === 429)));
        $this->assertSame($inside, $this->failuresCounted($address));
    }

    public function test_successes_sent_together_leave_nothing_counted_against_the_source(): void
    {
        $this->stopTheClock();
        LimiterStore::use($this->app, 'database');
        $address = $this->ownAddress();

        [, $statuses] = $this->together($address, 20, 10, false);

        $this->assertSame(array_fill(0, 10, 200), $statuses);
        $this->assertSame(0, $this->failuresCounted($address));
    }

    /**
     * Stop the clock, here and in every call's process, so every count of the test is in one minute.
     */
    private function stopTheClock(): void
    {
        $this->travelTo(now()->addMinute()->startOfMinute()->addSeconds(10));
        $this->freezeTime();
    }

    /**
     * Make calls at once, each in a process of its own, released from one gate; a failing call waits
     * inside its operation at a second gate, which opens once every call has either reached its operation
     * or been answered.
     *
     * @param  string  $address  The address every call is made from.
     * @param  int  $failures  The class's failure number.
     * @param  int  $calls  How many calls.
     * @param  bool  $fail  Whether each call's operation refuses it.
     * @return array{0: int, 1: list<int>} How many reached their operation, and each call's status.
     */
    private function together(string $address, int $failures, int $calls, bool $fail): array
    {
        $run = bin2hex(random_bytes(4));
        [$gate, $insideGate] = ['test.gate:failures-'.$run, 'test.gate:failuresInside-'.$run];
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        foreach ([$gate, $insideGate] as $lock) {
            $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$lock]);
        }
        $callers = [];
        foreach (range(1, $calls) as $call) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentFailureCaller::command($gate, $insideGate, $address, $failures, $fail, now()->getTimestamp())],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $callers[] = [$process, $pipes];
        }
        foreach ($callers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A caller did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $inside = 0;
        $first = [];
        foreach ($callers as $n => [, $pipes]) {
            $first[$n] = (string) fgets($pipes[1]);
            if ($first[$n] === "inside\n") {
                $inside++;
            }
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$insideGate]);
        $statuses = [];
        foreach ($callers as $n => [$process, $pipes]) {
            $outcome = $first[$n] === "inside\n" ? (string) stream_get_contents($pipes[1]) : $first[$n].stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A caller failed: {$errors}");
            $this->assertMatchesRegularExpression('/^\d{3}$/', $outcome);
            $statuses[] = (int) $outcome;
        }

        return [$inside, $statuses];
    }

    /**
     * How many failures of the public reading class the limiter holds against an address now, read by
     * the key the limiter keeps them under.
     *
     * @param  string  $address  The address.
     */
    private function failuresCounted(string $address): int
    {
        $key = 'rateLimit:'.RateLimitClass::PublicReading->value.'Failures:address:'.hash('sha256', $address).':'.intdiv(now()->getTimestamp(), 60);

        return (int) $this->app->make(CacheFactory::class)->store(is_string($store = config('cache.limiter')) ? $store : null)->get($key, 0);
    }
}
