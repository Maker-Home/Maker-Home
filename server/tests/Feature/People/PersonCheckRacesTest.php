<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Area;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\People\NewPerson;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\People\ConcurrentPersonWrite;

/**
 * Guarded writes of people sent while another holds a person they name (docs/design.md API-26, MEM-14): each
 * runs in a process of its own, the check of its `If-Match` first in its transaction and then its writer, as
 * the API layer runs them. The check takes the rows its writer takes, in key order, so two writes that name
 * the same two people take turns, and the database ends neither transaction.
 *
 * The first write runs its check and waits at a gate the test holds; the second is let go and given a second
 * to reach its own locks; then the gate opens. A check that locked out of the writers' order would leave the
 * two waiting on each other there.
 *
 * A person's own date of birth given twice at once, each a different day, is written once: the second waits on
 * the first's lock, finds a day on record and is refused (PRM-10).
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PersonCheckRacesTest extends PeopleOperationsTestCase
{
    /** How many times each meeting is run. */
    private const int ROUNDS = 3;

    public function test_two_admins_suspending_each_other_at_once_take_turns(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $lower = $this->staff(self::everyPermissionOf([Area::Members]));
            $higher = $this->staff(self::everyPermissionOf([Area::Members]));
            $this->assertLessThan($higher->id, $lower->id);

            [$first, $second] = $this->meet(
                ['suspend', [$higher->public_id, $lower->public_id, $this->sessionOf($lower)]],
                ['suspend', [$lower->public_id, $higher->public_id, $this->sessionOf($higher)]],
                true,
            );

            $this->assertSame(['suspended', 'suspended'], [$first, $second]);
        }
    }

    public function test_a_merge_beside_a_guardianship_of_the_same_two_people_takes_turns(): void
    {
        $admin = $this->admin();
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $merged = $this->person(12);
            $kept = $this->person();
            $this->assertLessThan($kept->id, $merged->id);

            [$merge, $guardian] = $this->meet(
                ['merge', [$kept->public_id, $merged->public_id, $admin->public_id, $this->sessionOf($admin)]],
                ['guardian', [$merged->public_id, $kept->public_id]],
                false,
            );

            $this->assertNotSame('', $merge);
            $this->assertContains($guardian, ['added', 'notFound']);
            $this->assertSame($merge === 'merged' ? 'notFound' : 'added', $guardian, 'A guardianship waits for the merge, and finds the person merged away where it merged.');
        }
    }

    public function test_two_dates_of_birth_given_at_once_write_once(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $person = $this->asSomeone(fn (): Person => $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: 'Sample Person '.bin2hex(random_bytes(4)))));
            [$one, $two] = [$this->fixture->bornYearsAgo(30)->format('Y-m-d'), $this->fixture->bornYearsAgo(31)->format('Y-m-d')];

            $answers = $this->meet(['dateOfBirth', [$person->public_id, $person->public_id, $one]], ['dateOfBirth', [$person->public_id, $person->public_id, $two]], true);

            $this->assertEqualsCanonicalizing(['given', 'ownRecord'], $answers);
            $this->assertSame($answers[0] === 'given' ? $one : $two, $this->fresh($person)->date_of_birth);
            $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $person->public_id)->where('action', 'updated')->count(), 'One date of birth is written, once.');
        }
    }

    /**
     * A sign-in session of a person in which a second factor was just proven, by its public id.
     *
     * @param  Person  $person  The person.
     */
    private function sessionOf(Person $person): string
    {
        $caller = $this->asSomeone(fn (): Caller => $this->app->make(CallerFixture::class)->caller($person));
        $this->assertNotNull($caller->signInSessionId);

        return $caller->signInSessionId->value;
    }

    /**
     * Run the first write to its check and hold it there, let the second go for a second, then let the first
     * write, and give what each printed last.
     *
     * @param  array{0: string, 1: list<string>}  $first  The write held after its check, and what it is given.
     * @param  array{0: string, 1: list<string>}  $second  The write let go beside it, and what it is given.
     * @param  bool  $secondWaits  Whether the second, too, waits at the gate after its check.
     * @return array{0: string, 1: string}
     */
    private function meet(array $first, array $second, bool $secondWaits): array
    {
        $tail = bin2hex(random_bytes(4));
        [$startFirst, $startSecond, $write] = ["test.gate:personFirst-{$tail}", "test.gate:personSecond-{$tail}", "test.gate:personWrite-{$tail}"];
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $take = $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))');
        $give = $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
        foreach ([$startFirst, $startSecond, $write] as $gate) {
            $take->execute([$gate]);
        }
        $started = [];
        foreach ([[$first, $startFirst, $write], [$second, $startSecond, $secondWaits ? $write : '']] as [[$name, $values], $start, $then]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentPersonWrite::command($name, $values, $start, $then)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
            $started[] = [$process, $pipes];
        }
        $give->execute([$startFirst]);
        $this->assertSame("checked\n", fgets($started[0][1][1]), 'The first write did not pass its check.');
        $give->execute([$startSecond]);
        // The second is given a second to reach its locks: it waits on the first's, or takes them and waits. Only
        // a failure of it, on its error stream, ends the second sooner.
        $read = [$started[1][1][2]];
        $none = null;
        stream_select($read, $none, $none, 1);
        $give->execute([$write]);

        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $printed = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A write failed: {$printed} {$errors}");
            $this->assertSame('', $errors);
            $lines = explode("\n", $printed);
            $answers[] = (string) end($lines);
        }

        return [$answers[0], $answers[1]];
    }
}
