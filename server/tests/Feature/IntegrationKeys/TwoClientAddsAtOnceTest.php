<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\Permissions\SystemAdmins;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\IntegrationKeys\ConcurrentClientAdder;

/**
 * Two runs of `mh client add --frontend-key` under one new name at the same moment (docs/design.md
 * API-17, R250): each runs in a process of its own, released together from a gate, so their checks of the
 * name and the lock held from the check to the commit truly meet. One client and one live frontend's key
 * of the name are made, and the other run is refused, whichever passed its first check.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoClientAddsAtOnceTest extends IntegrationKeysTestCase
{
    public function test_two_runs_under_one_new_name_make_one_client_and_one_key_and_one_is_refused(): void
    {
        $admin = $this->app->make(PersonFixture::class)->withSignIn();
        $this->app->make(SystemAdmins::class)->grant($admin);
        $name = 'Frontend '.$this->ids->next()->value;
        $options = ['--for' => $admin->public_id, '--name' => $name, '--return-address' => ['https://frontend-'.bin2hex(random_bytes(4)).'.example.org/sign-in/return'], '--frontend-key' => true];
        $gate = 'test.gate:clientAdd-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $runs = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentClientAdder::command($gate, $options)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $runs[] = [$process, $pipes];
        }
        foreach ($runs as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A run did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $exits = [];
        foreach ($runs as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A run's process failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $this->assertMatchesRegularExpression('/^\d+$/', $outcome);
            $exits[] = (int) $outcome;
        }

        sort($exits);
        $this->assertSame([0, 1], $exits, 'One run made them and the other was refused.');
        $this->assertSame(1, DB::table('oauth_clients')->where('name', $name)->count());
        $this->assertCount(1, $this->app->make(IntegrationKeyService::class)->liveFrontendKeysNamed($name));
    }
}
