<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Models\Events\Event;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TeachingOffers\ConcurrentAcceptance;

/**
 * An offer to teach accepted twice at once (docs/design.md EVT-18): each in a process of its own, released
 * together from a gate. One acceptance makes the class and the other is refused as ended, so one class is
 * made.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TeachingOfferRacesTest extends TeachingOffersTestCase
{
    public function test_of_two_acceptances_at_once_one_makes_the_class(): void
    {
        $course = $this->neededCourse();
        [$teacher, $as] = $this->teacherOf($course);
        $starts = $this->starts();
        $id = (string) $this->offer($teacher, ['courseId' => $course->public_id, 'starts' => $starts], $as)->assertStatus(201)->json('id');
        $before = $this->stored(Event::class)->where('course_id', $course->id)->count();
        $gate = 'test.gate:teachingOffer-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentAcceptance::command($id, $starts[0], $gate),
            ConcurrentAcceptance::command($id, $starts[0], $gate),
        ]);

        sort($answers);
        $this->assertSame(['accepted', 'offerEnded'], $answers);
        $this->assertSame($before + 1, $this->stored(Event::class)->where('course_id', $course->id)->count());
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
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
