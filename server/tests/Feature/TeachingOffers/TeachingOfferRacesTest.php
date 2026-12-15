<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Models\Sessions\Session;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TeachingOffers\ConcurrentAcceptance;

/**
 * Offers to teach accepted at once (docs/design.md EVT-18, EVT-11): each in a process of its own, released
 * together from a gate. One offer accepted twice makes one class, the other refused as ended. Two offers
 * for one class accepted at once both put their instructor on it, and an acceptance at the moment an admin
 * names who teaches the class takes off nobody the admin named.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TeachingOfferRacesTest extends TeachingOffersTestCase
{
    public function test_of_two_acceptances_at_once_one_makes_the_class(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        $starts = $this->starts();
        $id = (string) $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $starts], $as)->assertStatus(201)->json('id');
        [$admin] = $this->sessionsAdmin();
        $before = $this->stored(Session::class)->where('program_id', $program->id)->count();
        $gate = 'test.gate:teachingOffer-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentAcceptance::command($id, $starts[0], $admin->public_id, $gate),
            ConcurrentAcceptance::command($id, $starts[0], $admin->public_id, $gate),
        ]);

        sort($responses);
        $this->assertSame(['accepted', 'offerEnded'], $responses);
        $this->assertSame($before + 1, $this->stored(Session::class)->where('program_id', $program->id)->count());
    }

    public function test_two_offers_for_one_class_accepted_at_once_both_teach_it(): void
    {
        $program = $this->demandProgram();
        [$first, $asFirst] = $this->teacherOf($program);
        [$second, $asSecond] = $this->teacherOf($program);
        $session = $this->classIn($program, 48);
        $ids = [];
        foreach ([[$first, $asFirst], [$second, $asSecond]] as [$teacher, $as]) {
            $ids[] = (string) $this->offer($teacher, ['sessionId' => $session->public_id], $as)->assertStatus(201)->json('id');
        }
        [$admin] = $this->sessionsAdmin();
        $gate = 'test.gate:teachingOffer-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(static fn (string $id): string => ConcurrentAcceptance::command($id, '', $admin->public_id, $gate), $ids));

        $this->assertSame(['accepted', 'accepted'], $responses);
        $this->assertSame([$first->id, $second->id], $this->teachers($session));
    }

    public function test_an_acceptance_at_the_moment_an_admin_names_who_teaches_the_class_takes_off_nobody_the_admin_named(): void
    {
        $program = $this->demandProgram();
        [$offering, $as] = $this->teacherOf($program);
        [$named] = $this->teacherOf($program);
        $session = $this->classIn($program, 48);
        $id = (string) $this->offer($offering, ['sessionId' => $session->public_id], $as)->assertStatus(201)->json('id');
        [$admin] = $this->sessionsAdmin();
        $gate = 'test.gate:teachingOffer-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentAcceptance::command($id, '', $admin->public_id, $gate),
            ConcurrentAcceptance::naming($session->public_id, [$named->public_id], $gate),
        ]);

        $this->assertSame(['accepted', 'named'], $responses);
        // The admin names the class whole: one named after the acceptance leaves the offer's instructor off.
        $this->assertContains($named->id, $this->teachers($session), 'The acceptance took off nobody the admin named.');
    }

    /**
     * The row keys of who teaches a class now, in order.
     *
     * @param  Session  $session  The class.
     * @return list<int>
     */
    private function teachers(Session $session): array
    {
        $keys = array_values(array_map(intval(...), DB::table('session_instructors')->where('session_id', $session->id)->pluck('person_id')->all()));
        sort($keys);

        return $keys;
    }

    /**
     * Start each command, wait until each is ready at the gate, open the gate, and read each answer.
     *
     * @param  string  $gate  The session lock the processes wait at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> What each printed, in the order started.
     */
    private function runTogether(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
