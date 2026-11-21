<?php

declare(strict_types=1);

namespace Tests\Feature\AppData;

use App\Models\AppData\AppData;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AppData\ConcurrentAppDataChange;

/**
 * Two changes of what an app keeps about a person sent at once (docs/design.md API-27, API-26): each
 * runs in a process of its own, released together from a gate, so they truly meet, the first of them
 * before anything is kept. Each names its own property, and both land: the object holds both, in one row.
 * A change sent with the app's removal leaves nothing kept for the app, whichever wins.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AppDataRacesTest extends AppDataTestCase
{
    public function test_two_changes_sent_at_once_both_land_in_one_object(): void
    {
        [$person, $as, $client] = $this->throughApp();

        $this->assertSame(['changed', 'changed'], $this->runTogether($person, $client, ['first', 'second']));

        $this->assertSame(1, $this->stored(AppData::class)->where('person_id', $person->id)->count());
        $this->assertEquals(['first' => true, 'second' => true], self::withoutTags($this->read($person, $client, $as)->assertStatus(200)->json('data')));
    }

    public function test_a_change_sent_with_the_apps_removal_leaves_nothing_whichever_wins(): void
    {
        [$person, , $client] = $this->throughApp();

        [$changed, $removed] = $this->runTogether($person, $client, ['first', 'remove']);

        $this->assertSame('removed', $removed);
        $this->assertContains($changed, ['changed', 'notFound']);
        $this->assertSame(0, $this->stored(AppData::class)->where('client_id', $client->public_id)->count(), 'Nothing is kept for an app removed.');
    }

    /**
     * Run several acts in processes of their own, released together, and give what each printed, in the
     * order given.
     *
     * @param  Person  $person  The person.
     * @param  Client  $client  The app.
     * @param  list<string>  $acts  Each act: a property to set, or `remove`.
     * @return list<string>
     */
    private function runTogether(Person $person, Client $client, array $acts): array
    {
        $gate = 'test.gate:appData-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($acts as $act) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentAppDataChange::command($person->public_id, $client->public_id, $act, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), 'A process failed.');
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
