<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\Registration;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Registrations\ConcurrentRegistration;
use Tests\Support\TestClock;

/**
 * A registration on the strength of a certification on its way, made while the earlier seat it rests on
 * is being canceled (docs/design.md CERT-5): the registration takes the earlier registration's row for
 * share, so it waits for the cancel that holds the row, then sees it canceled and is refused
 * `certificationRequired`. No later registration is left resting on a seat that is gone.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class OnItsWayRacesTest extends OnItsWayTestCase
{
    public function test_a_registration_made_while_its_earlier_seat_is_canceled_waits_for_the_cancel_and_is_refused(): void
    {
        $earlierCourse = $this->course();
        $safety = $this->grants($earlierCourse);
        $earlier = $this->classOf($earlierCourse, 3);
        $later = $this->classOf($this->course(requires: $safety), 10);
        $member = $this->member();
        $seat = $this->registrations->registered($earlier, $member)->registrations[0];
        $gate = 'test.gate:onItsWay-'.bin2hex(random_bytes(4));
        $cancel = $this->connection();
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto(ConcurrentRegistration::command($member->public_id, $later->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The process did not get ready.');

        // Where a cancel of the earlier seat stands once it holds the registration's row, before it commits.
        $cancel->beginTransaction();
        $cancel->prepare('SELECT id FROM event_registrations WHERE id = ? FOR UPDATE')->execute([$seat->id]);
        $cancel->prepare('UPDATE event_registrations SET canceled_at = now() WHERE id = ?')->execute([$seat->id]);
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $this->waitUntilBlocked($gatekeeper, $process);
        $cancel->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "The process failed: {$answer} {$errors}");

        $this->assertSame('certificationRequired', $answer, 'The registration waited for the cancel and saw it.');
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $later->id)->count());
    }

    /**
     * Wait until a session of the test's database waits for a row's lock, or the process has ended, for
     * half a minute at most.
     *
     * @param  \PDO  $watcher  A connection of the test's own.
     * @param  resource  $process  The process.
     */
    private function waitUntilBlocked(\PDO $watcher, mixed $process): void
    {
        $waiting = $watcher->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock' AND wait_event <> 'advisory'");
        $deadline = microtime(true) + 30.0;
        do {
            $waiting->execute();
            $blocked = (int) $waiting->fetchColumn() > 0;
            $running = proc_get_status($process)['running'];
        } while (! $blocked && $running && microtime(true) < $deadline);
    }

    /**
     * A database connection of the test's own, apart from the application's.
     */
    private function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
