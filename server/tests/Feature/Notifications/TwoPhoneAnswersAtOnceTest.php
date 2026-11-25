<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Notifications\ConcurrentPhoneAnswer;

/**
 * Two right answers to the code texted to one number at the same moment (docs/design.md SEC-14): each runs
 * in a process of its own, released together from a gate, so their writes truly meet. The number is
 * confirmed once, the code used once, and both are answered that it is confirmed, never with a database
 * error.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoPhoneAnswersAtOnceTest extends PhoneConfirmationTestCase
{
    public function test_two_right_answers_at_once_confirm_the_number_once(): void
    {
        // The processes read the machine's clock, so the code is asked at the machine's time too.
        $this->travelTo(new \DateTimeImmutable);
        [$person, $own] = $this->asker();
        $this->phone($person, '+1 555 040 6401', confirmed: false);
        $code = $this->codeTexted($person, $own);
        $point = $this->phonePoint($person);
        $gate = 'test.gate:phoneAnswers-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach (['198.51.100.71', '198.51.100.72'] as $address) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentPhoneAnswer::command($gate, $person->public_id, $code, $address)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $answers[] = [$process, $pipes];
        }
        foreach ($answers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An answer did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($answers as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An answer failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        $this->assertSame(['confirmed', 'confirmed'], $outcomes);
        $this->assertNotNull($this->phonePoint($person)->confirmed_at);
        $this->assertSame(1, DB::table('audit_entries')->where('record_table', 'contact_points')->where('record_public_id', $point->public_id)->where('action', 'updated')->count(), 'The number was confirmed once.');
        $this->assertSame(0, (int) DB::table('phone_confirmation_codes')->where('person_id', $person->id)->value('wrong_answers'));
    }
}
