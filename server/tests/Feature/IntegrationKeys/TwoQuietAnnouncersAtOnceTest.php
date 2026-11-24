<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\IntegrationKeys\ConcurrentQuietAnnouncer;

/**
 * Two announcements of quiet keys running at the same moment (docs/design.md INT-14): each runs in a
 * process of its own, released together from a gate, so their claims truly meet. A key gone quiet is
 * announced once, by one of them, and neither fails.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoQuietAnnouncersAtOnceTest extends IntegrationKeysTestCase
{
    public function test_two_announcers_of_a_quiet_key_at_once_announce_it_once(): void
    {
        // The announcers run on the real clock: the key is made two hours ago, expected every ten minutes.
        $this->travelTo(now()->subHours(2));
        $key = $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemJobView, Permission::SystemScheduledJobView], null, 600, $this->ids->next())->key;
        $this->travelBack();
        $gate = 'test.gate:quietKeys-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $announcers = [];
        for ($i = 0; $i < 2; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentQuietAnnouncer::command($gate)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $announcers[] = [$process, $pipes];
        }
        foreach ($announcers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An announcer did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        foreach ($announcers as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An announcer failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $this->assertMatchesRegularExpression('/^\d+$/', $outcome);
        }

        $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::IntegrationQuiet->value)->where('ids->integrationKeyId', $key->public_id)->count());
        $this->assertNotNull(DB::table('key_activity')->where('integration_key_id', $key->id)->value('quiet_announced_at'));
    }
}
