<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Models\Hardware\Hardware;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Access\ConcurrentAccessCheck;
use Tests\Support\Hardware\DeviceKeys;

/**
 * The same check sent twice at the same moment, each in a process of its own, released together from a
 * gate (docs/design.md ACC-8, ACC-13): both are answered alike, and each is recorded, so two records are
 * written. The credential is an access card at a reader that reads cards: a check of one takes no lock
 * and keeps nothing to be claimed, so neither waits on the other.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoChecksAtOnceTest extends AccessTestCase
{
    public function test_the_same_check_twice_at_once_is_answered_alike_and_recorded_twice(): void
    {
        $as = $this->admin()['headers'];
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Card reader '.$this->ids->next()->value, 'type' => 'reader', 'credentialTypes' => ['accessCard']], $as)->assertStatus(201);
        $key = DeviceKeys::make($this->app, (new Hardware)->newQuery()->where('public_id', (string) $added->json('id'))->sole(), $this->people->person()->publicId())->text->text();
        $person = $this->states->inGrace('Sample Member One');
        $cards = $this->app->make(AccessCardFixture::class);
        $code = $cards->newNumber();
        $cards->assign($person, $code);
        // The other processes read the stored settings, so the test's waiver is named there too.
        $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->settings->text(RegistrationSettings::WAIVER_AGREEMENT));
        $before = $this->lastRecord();

        $answers = $this->together(['code' => $code, 'key' => $key, 'address' => $this->address], 2);

        $expected = '200 {"allowed":true,"reason":"","line1":"Sample Member One","line2":"Payment overdue","sessionId":"","seconds":0,"missingAgreements":[]}';
        $this->assertSame([$expected, $expected], $answers);
        $records = $this->recordsAfter($before);
        $this->assertCount(2, $records);
        $this->assertSame([$person->id, $person->id], [$records[0]->person_id, $records[1]->person_id]);
    }

    /**
     * Send one check from several processes at once, released from one gate.
     *
     * @param  array{code: string, key: string, address: string}  $call  The check.
     * @param  int  $times  How many processes send it.
     * @return list<string> Each process's status and body.
     */
    private function together(array $call, int $times): array
    {
        $gate = 'test.gate:accessCheck-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $senders = [];
        for ($i = 0; $i < $times; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentAccessCheck::command([...$call, 'gate' => $gate])],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $senders[] = [$process, $pipes];
        }
        foreach ($senders as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A sender did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($senders as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A sender failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
