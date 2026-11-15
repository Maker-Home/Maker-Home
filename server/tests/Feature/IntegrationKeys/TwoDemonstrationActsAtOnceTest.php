<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\IntegrationKeys\ConcurrentDemonstrationSetter;

/**
 * Putting a key in a demonstration and taking it out of one at the same moment, each in a process of its
 * own, released together from a gate (docs/design.md R576, AUD-1): one goes after the other under the
 * lock on the key. The key ends whole, either in the demonstration or in none, never with a name and no
 * end, and the audit trail holds one entry for each change that was made: one where the clearing found
 * nothing to clear, two where it came second.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoDemonstrationActsAtOnceTest extends IntegrationKeysTestCase
{
    public function test_a_setting_and_a_clearing_at_once_leave_the_key_whole_with_an_entry_for_each_change(): void
    {
        foreach (range(1, 3) as $round) {
            $key = $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemJobView], null, null, $this->ids->next())->key;

            $this->together($key);

            $row = DB::table('integration_keys')->where('id', $key->id)->first(['demonstration_name', 'demonstration_ends_at']);
            $this->assertNotNull($row);
            $this->assertSame($row->demonstration_name === null, $row->demonstration_ends_at === null, 'The key is whole, round '.$round.'.');
            $this->assertSame($row->demonstration_name === null ? 2 : 1, $this->entries($key->public_id, 'updated'), 'One entry for each change, round '.$round.'.');
        }
    }

    /**
     * Set and clear a key's demonstration at once, each in a process of its own, released from one gate.
     *
     * @param  IntegrationKey  $key  The key.
     */
    private function together(IntegrationKey $key): void
    {
        $gate = 'test.gate:keyDemonstrations-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $acts = [];
        foreach (['frontDoor', null] as $name) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentDemonstrationSetter::command($gate, $key->public_id, $name)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $acts[] = [$process, $pipes];
        }
        foreach ($acts as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An act did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        foreach ($acts as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An act failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $this->assertSame('done', $outcome);
        }
    }
}
