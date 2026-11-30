<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Settings\SettingsStore;
use App\Support\Hardware\HardwareSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Hardware\ConcurrentHardwareAct;
use Tests\Support\Hardware\PlainHttpSetting;

/**
 * Two acts on one piece of hardware at the same moment, each in a process of its own, released together
 * from a gate (docs/design.md HW-4, R576, AUD-1). Two makings of a key tied to one piece make one key:
 * one is made and the other is refused as the piece holds a working key. Putting a reader in a demonstration and taking it out at
 * once leave it whole, either in the demonstration or in none, with one audit entry for each change made.
 * Two moves at once to a place with room for one more piece locate one of them (R605). Turning plain HTTP
 * for legacy hardware on as the last legacy key is revoked ends with it off, whichever goes first (SEC-68).
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoHardwareActsAtOnceTest extends HardwareTestCase
{
    public function test_two_makings_of_a_key_for_one_piece_at_once_make_one_key(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            $added = $this->addReader($admin['headers']);
            $subject = $added['id'].':'.$admin['personId'];

            $outcomes = $this->together([[ConcurrentHardwareAct::MAKE_KEY, $subject], [ConcurrentHardwareAct::MAKE_KEY, $subject]]);

            sort($outcomes);
            $this->assertSame(['key', 'takenByAnother'], $outcomes, 'One making is given the key, round '.$round.'.');
            $keys = $this->stored(IntegrationKey::class)->whereIn('hardware_id', $this->stored(Hardware::class)->where('public_id', $added['id'])->select('id'))->count();
            $this->assertSame(1, $keys, 'One key is made, round '.$round.'.');
        }
    }

    public function test_a_setting_and_a_clearing_at_once_leave_the_reader_whole_with_an_entry_for_each_change(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            $reader = $this->reader($admin['headers']);
            $before = $this->hardwareEntries($reader['id'], 'updated');

            $this->assertSame(['done', 'done'], $this->together([[ConcurrentHardwareAct::DEMONSTRATE, $reader['id']], [ConcurrentHardwareAct::CLEAR, $reader['id']]]));

            $row = DB::table('hardware')->where('public_id', $reader['id'])->first(['demonstration_name', 'demonstration_ends_at']);
            $this->assertNotNull($row);
            $this->assertSame($row->demonstration_name === null, $row->demonstration_ends_at === null, 'The reader is whole, round '.$round.'.');
            $this->assertSame($row->demonstration_name === null ? 2 : 1, $this->hardwareEntries($reader['id'], 'updated') - $before, 'One entry for each change, round '.$round.'.');
        }
    }

    public function test_two_moves_at_once_to_a_place_with_room_for_one_locate_one_piece(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            $toolId = (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value], $admin['headers'])->assertStatus(201)->json('id');
            foreach (range(1, 7) as $piece) {
                $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Reader '.$piece, 'type' => 'reader', 'location' => ['type' => 'tool', 'id' => $toolId]], $admin['headers'])->assertStatus(201);
            }
            $first = $this->addReader($admin['headers']);
            $second = $this->addReader($admin['headers']);

            $outcomes = $this->together([[ConcurrentHardwareAct::LOCATE, $first['id'].':'.$toolId], [ConcurrentHardwareAct::LOCATE, $second['id'].':'.$toolId]]);

            sort($outcomes);
            $this->assertSame(['done', 'locationFull'], $outcomes, 'One piece takes the last room, round '.$round.'.');
            $this->assertCount(8, (array) $this->callOperation('GET', '/api/v1/tools/'.$toolId, headers: $admin['headers'])->json('hardware'));
        }
    }

    public function test_turning_plain_http_on_as_the_last_legacy_key_is_revoked_ends_with_it_off(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            PlainHttpSetting::noneLeft();
            $legacy = $this->legacyReader($admin['headers']);

            $outcomes = $this->together([[ConcurrentHardwareAct::REVOKE_KEY, $legacy['id']], [ConcurrentHardwareAct::TURN_ON_PLAIN_HTTP, $legacy['id']]]);

            sort($outcomes);
            $this->assertContains($outcomes, [['done', 'done'], ['done', 'malformed']], 'Round '.$round.'.');
            $settings = $this->app->make(SettingsStore::class);
            $this->assertFalse($settings->storedValue($settings->declared(HardwareSettings::PLAIN_HTTP_ENABLED) ?? throw new \LogicException('Declared.')), 'It ends off, round '.$round.'.');
        }
    }

    /**
     * Run acts at once, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: string, 1: string}>  $acts  Each act and its subject.
     * @return list<string> What each printed.
     */
    private function together(array $acts): array
    {
        $gate = 'test.gate:hardware-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $running = [];
        foreach ($acts as [$act, $subject]) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentHardwareAct::command($gate, $act, $subject)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An act did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($running as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An act failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        return $outcomes;
    }
}
