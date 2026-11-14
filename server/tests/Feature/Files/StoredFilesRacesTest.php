<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Files\ConcurrentFileKeep;

/**
 * A file kept for a person while that person is merged into another, or deleted (docs/design.md SEC-17;
 * decision 51 of the plan; the StoredFiles header): each runs in a process of its own. The keep is held
 * open with its file written, and the merge or the delete is then let go: the keep holds the person's
 * row, so the merge waits and then moves the file to the person kept, and the delete waits and then
 * finds the file and is refused. Either way no file is left on a record that is merged or gone.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class StoredFilesRacesTest extends FilesTestCase
{
    /** How long the test waits to see whether the second process finished before the keep committed. */
    private const int WAIT_SECONDS = 3;

    public function test_a_merge_sent_while_a_file_is_kept_for_the_person_merged_moves_that_file_to_the_person_kept(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();

        [$keep, $merge] = $this->runAgainstAKeep($merged, ConcurrentFileKeep::mergeCommand($kept->public_id, $merged->public_id, $this->gate('merge')));

        $this->assertSame(['kept', 'merged'], [$keep, $merge]);
        $this->assertSame(0, DB::table('stored_files')->where('owner_id', $merged->id)->count(), 'Nothing is left on the person merged away.');
        $this->assertSame(1, DB::table('stored_files')->where('purpose', ConcurrentFileKeep::PURPOSE)->where('owner_id', $kept->id)->count());
    }

    public function test_a_delete_sent_while_a_file_is_kept_for_the_record_is_refused_once_the_file_commits(): void
    {
        $person = $this->people->person();

        [$keep, $delete] = $this->runAgainstAKeep($person, ConcurrentFileKeep::deleteCommand($person->public_id, $this->gate('delete')));

        $this->assertSame(['kept', 'refused'], [$keep, $delete], 'The guard counts under the record\'s lock, so it sees the file.');
        $this->assertSame(1, DB::table('people')->where('id', $person->id)->count());
        $this->assertSame(1, DB::table('stored_files')->where('owner_id', $person->id)->count());
    }

    /**
     * Keep a file for a person in a process of its own, held open once written; let another process go;
     * give it a few seconds to finish, which it does only if nothing holds it back; then let the keep
     * commit, and give what each printed.
     *
     * @param  Person  $owner  Whose file it is.
     * @param  string  $other  The `php -r` code of the other process, which waits at the gate `other`.
     * @return array{0: string, 1: string}
     */
    private function runAgainstAKeep(Person $owner, string $other): array
    {
        $keepGate = $this->gate('keep');
        $commitGate = $this->gate('commit');
        $gatekeeper = $this->gatekeeper();
        foreach ([$keepGate, $commitGate, $this->gate('merge'), $this->gate('delete')] as $gate) {
            $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        }
        $keeping = $this->start(ConcurrentFileKeep::keepCommand($this->pluginRoot, $this->storage->id->value, $owner->public_id, bin2hex($this->picture()), $keepGate, $commitGate));
        $acting = $this->start($other);
        foreach ([$keeping, $acting] as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }

        $this->open($gatekeeper, $keepGate);
        $this->assertSame("held\n", fgets($keeping[1][1]), 'The keep did not write its file.');
        $this->open($gatekeeper, $this->gate('merge'));
        $this->open($gatekeeper, $this->gate('delete'));
        $read = [$acting[1][1]];
        $none = null;
        stream_select($read, $none, $none, self::WAIT_SECONDS);
        $this->open($gatekeeper, $commitGate);

        return [$this->finish($keeping), $this->finish($acting)];
    }

    /**
     * A gate of this test's own.
     *
     * @param  string  $name  Which.
     */
    private function gate(string $name): string
    {
        return 'test.gate:storedFiles-'.$name.'-'.spl_object_id($this);
    }

    /**
     * A connection of the test's own that holds the gates.
     */
    private function gatekeeper(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Open a gate.
     *
     * @param  \PDO  $gatekeeper  The connection that holds it.
     * @param  string  $gate  The gate.
     */
    private function open(\PDO $gatekeeper, string $gate): void
    {
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
    }

    /**
     * Start a process.
     *
     * @param  string  $command  Its `php -r` code.
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function start(string $command): array
    {
        $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * Wait for a process to end, and give what it printed after it was ready.
     *
     * @param  array{0: resource, 1: array<int, resource>}  $started  The process and its pipes.
     */
    private function finish(array $started): string
    {
        [$process, $pipes] = $started;
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
        $this->assertSame('', $errors);

        return $answer;
    }
}
