<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\IntegrationKeys\ConcurrentVolumeRaiser;

/**
 * Two judgements of the keys' volumes running at the same moment (docs/design.md SEC-28): each runs in a
 * process of its own, released together from a gate, so their claims truly meet. A key far above its norm
 * on the day just ended is counted once, by one of them, and neither fails.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoVolumeJudgesAtOnceTest extends IntegrationKeysTestCase
{
    public function test_two_judges_at_once_count_a_keys_day_once(): void
    {
        // The judges run on the real clock: the key calls twice a day for eight days, then 21 times yesterday.
        $today = now()->utc()->startOfDay();
        $this->travelTo($today->copy()->subDays(9)->addHours(9));
        $key = $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemJobView, Permission::SystemScheduledJobView], null, null, $this->ids->next())->key;
        $addresses = $this->app->make(KeyAddresses::class);
        for ($back = 9; $back >= 1; $back--) {
            $this->travelTo($today->copy()->subDays($back)->addHours(9));
            for ($call = 0; $call < ($back === 1 ? 21 : 2); $call++) {
                $addresses->count($key, '203.0.113.41');
            }
        }
        $this->travelBack();
        $gate = 'test.gate:keyVolumes-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $judges = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentVolumeRaiser::command($gate)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $judges[] = [$process, $pipes];
        }
        foreach ($judges as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A judge did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $counted = [];
        foreach ($judges as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A judge failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $this->assertMatchesRegularExpression('/^\d+$/', $outcome);
            $counted[] = (int) $outcome;
        }

        $subject = $key->public_id.' '.$today->copy()->subDay()->format('Y-m-d');
        $this->assertSame(1, array_sum($counted));
        $this->assertSame([1], array_map(static fn (mixed $count): int => (int) $count, DB::table('security_events')->where('type', SecurityEventType::KeyUnusualVolume->value)->where('subject', $subject)->pluck('count')->all()));
    }
}
