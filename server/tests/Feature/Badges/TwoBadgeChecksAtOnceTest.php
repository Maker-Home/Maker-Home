<?php

declare(strict_types=1);

namespace Tests\Feature\Badges;

use App\Enums\Access\AccessCredentialType;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Access\ConcurrentAccessCheck;

/**
 * One badge's code checked twice at the same moment, each in a process of its own, released together from
 * a gate (docs/design.md ACC-5, ACC-13, R228): one is allowed and the other is refused as used, since
 * the second claim of the code waits on the first and finds it taken once that commits. Both are
 * recorded, with the person and the type.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoBadgeChecksAtOnceTest extends BadgesTestCase
{
    public function test_one_code_checked_twice_at_once_is_allowed_once_and_refused_once_as_used(): void
    {
        $made = $this->makeKey($this->admin()['headers']);
        $person = $this->states->inGoodStanding('Sample Member One');
        $phone = $this->phoneOf($person);
        $this->check($this->codeOfPhone($phone, $person, 3), $made['headers'])->assertJsonPath('allowed', true);
        $code = $this->codeOfPhone($phone, $person, 1);
        // The other processes read the stored settings, so the test's waiver is named there too.
        $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->settings->text(RegistrationSettings::WAIVER_AGREEMENT));
        $before = $this->lastRecord();

        $answers = $this->together(['code' => $code, 'key' => $made['key'], 'address' => $this->address], 2);

        sort($answers);
        $this->assertSame([
            '200 {"allowed":false,"reason":"badgeReplayed","line1":"Code already used","line2":"Wait for a new code","sessionId":"","seconds":0,"missingAgreements":[]}',
            '200 {"allowed":true,"reason":"","line1":"Sample Member One","line2":"Go ahead","sessionId":"","seconds":0,"missingAgreements":[]}',
        ], $answers);
        $records = $this->recordsAfter($before);
        $this->assertCount(2, $records);
        foreach ($records as $record) {
            $this->assertSame([$person->id, AccessCredentialType::Badge], [$record->person_id, $record->credential_type]);
        }
        $this->assertSame(1, DB::table('badge_enrollment_uses')->where('badge_enrollment_id', $phone['enrollment']->id)->count());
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
