<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Models\People\Person;
use App\Models\People\PersonPhoto;
use App\Models\People\ProfileFieldValue;
use App\Models\WebsiteDirectory\WebsiteDirectoryListing;
use App\Support\Files\FilesSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\People\ConcurrentPersonProfileWrite;

/**
 * A write of the directory part sent with a merge of its person (docs/design.md MEM-14, DIR-1, MEM-13):
 * each runs in a process of its own, released together from a gate, so they truly meet. A listing's
 * choice, a value and a photo each either land before the merge and are moved to the person kept, or
 * find their person merged and are answered as not found, so nothing is left on a record that is
 * nobody, and no photo's file is left that no lookup finds again.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PersonProfileRacesTest extends PersonProfileTestCase
{
    public function test_a_choice_sent_with_a_merge_of_its_person_is_left_on_nobody_merged_away(): void
    {
        [$kept, $merged] = $this->pair();

        [$chosen, $merge] = $this->runTogether([['choose', [$merged->public_id]], ['merge', [$kept->public_id, $merged->public_id]]]);

        $this->assertSame('merged', $merge);
        $this->assertContains($chosen, ['chosen', 'notFound']);
        $this->assertSame(0, $this->stored(WebsiteDirectoryListing::class)->where('person_id', $merged->id)->count(), 'No listing names the person merged away.');
        $this->assertSame($chosen === 'chosen' ? 1 : 0, $this->stored(WebsiteDirectoryListing::class)->where('person_id', $kept->id)->count());
    }

    public function test_a_value_sent_with_a_merge_of_its_person_is_left_on_nobody_merged_away(): void
    {
        [$kept, $merged] = $this->pair();
        $field = $this->field();

        [$set, $merge] = $this->runTogether([['set', [$merged->public_id, $field->key, 'Sent beside a merge']], ['merge', [$kept->public_id, $merged->public_id]]]);

        $this->assertSame('merged', $merge);
        $this->assertContains($set, ['set', 'notFound']);
        $this->assertSame(0, $this->stored(ProfileFieldValue::class)->where('person_id', $merged->id)->count(), 'No value names the person merged away.');
        $this->assertSame($set === 'set' ? 1 : 0, $this->stored(ProfileFieldValue::class)->where('person_id', $kept->id)->where('profile_field_id', $field->id)->count());
    }

    public function test_a_photo_sent_with_a_merge_of_its_person_is_left_on_nobody_merged_away(): void
    {
        [$kept, $merged] = $this->pair();

        [$photo, $merge] = $this->runTogether([['photo', [$merged->public_id]], ['merge', [$kept->public_id, $merged->public_id]]]);

        $this->assertSame('merged', $merge);
        $this->assertContains($photo, ['kept', 'notFound']);
        $this->assertSame(0, $this->stored(PersonPhoto::class)->where('person_id', $merged->id)->count(), 'No photo names the person merged away.');
        $this->assertSame($photo === 'kept' ? 1 : 0, $this->stored(PersonPhoto::class)->where('person_id', $kept->id)->count());
    }

    /**
     * Two people, the first to be kept and the second merged into them.
     *
     * @return array{0: Person, 1: Person}
     */
    private function pair(): array
    {
        return [$this->people->person(), $this->people->person()];
    }

    /**
     * Run several writes in processes of their own, released together, and give what each printed, in
     * the order they were given.
     *
     * @param  list<array{0: string, 1: list<string>}>  $writes  Each write and what it is given.
     * @return list<string>
     */
    private function runTogether(array $writes): array
    {
        $gate = 'test.gate:directoryWrite-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $storage = $this->settings->text(FilesSettings::PLUGIN);
        $started = [];
        foreach ($writes as [$write, $values]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentPersonProfileWrite::command($write, $values, $gate, $this->pluginRoot, $storage)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
