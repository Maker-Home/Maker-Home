<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Enums\Catalogue\Level;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\People\ConcurrentLegalNameWrite;

/**
 * A change of a legal name sent while an ID check of the person is being recorded (docs/design.md MEM-13,
 * MEM-18): each runs in a process of its own. The check holds the person's row first, with a name or
 * without, and stays open at a gate the test holds; the change then waits on the row, and once the check
 * commits it reads the lock, so it is refused. A person's own change is refused as locked, and an admin's
 * correction of their own name, sent with a reason, is refused as their own record.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class LegalNameRacesTest extends IdentityChecksTestCase
{
    public function test_a_change_sent_while_a_check_is_recorded_waits_for_it_and_is_refused_as_locked(): void
    {
        $person = $this->person();

        $this->assertSame('legalNameLocked', $this->beside($person, 'change', [$person->public_id, 'Changed Meanwhile']));
        $this->assertNotSame('Changed Meanwhile', $this->fresh($person)->legal_name);
    }

    public function test_an_admin_s_own_correction_sent_while_a_check_is_recorded_is_refused_as_their_own(): void
    {
        $admin = $this->staff(Level::Edit);

        $this->assertSame('ownRecord', $this->beside($admin, 'correct', [$admin->public_id, 'My Own Meanwhile', 'A reason.', $admin->public_id]));
        $this->assertNotSame('My Own Meanwhile', $this->fresh($admin)->legal_name);
    }

    /**
     * Record a check of a person in a process that stays open at a gate, start a write in another, give it
     * a moment to land, then open the gate, and give what the write printed.
     *
     * @param  Person  $person  Whose check it is.
     * @param  string  $write  The write sent beside it.
     * @param  list<string>  $values  What the write is given.
     */
    private function beside(Person $person, string $write, array $values): string
    {
        $gate = 'test.gate:legalNameWrite-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $check = proc_open([PHP_BINARY, '-r', ConcurrentLegalNameWrite::command('check', [$person->public_id, $this->person()->public_id, $gate])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $checkPipes, dirname(__DIR__, 3));
        $this->assertIsResource($check);
        $this->assertSame("recorded\n", fgets($checkPipes[1]), 'The check was not recorded.');
        $other = proc_open([PHP_BINARY, '-r', ConcurrentLegalNameWrite::command($write, $values)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $otherPipes, dirname(__DIR__, 3));
        $this->assertIsResource($other);
        $this->assertSame("ready\n", fgets($otherPipes[1]), 'The write did not get ready.');
        // The write is given two seconds to land: a write that does not wait on the check's row answers in them.
        $read = [$otherPipes[1]];
        $none = null;
        $early = stream_select($read, $none, $none, 2);
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);

        $answer = (string) stream_get_contents($otherPipes[1]);
        $errors = (string) stream_get_contents($otherPipes[2]).(string) stream_get_contents($checkPipes[2]);
        $committed = (string) stream_get_contents($checkPipes[1]);
        foreach ([$checkPipes, $otherPipes] as $pipes) {
            fclose($pipes[1]);
            fclose($pipes[2]);
        }
        $this->assertSame(0, proc_close($check), "The check failed: {$errors}");
        $this->assertSame(0, proc_close($other), "The write failed: {$answer} {$errors}");
        $this->assertSame(['', 'committed'], [$errors, $committed]);
        $this->assertSame(0, $early, "The write answered {$answer} while the check was open.");

        return $answer;
    }
}
