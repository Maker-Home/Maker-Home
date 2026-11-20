<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\ActorContext;
use App\Enums\Integrations\PluginState;
use App\Models\People\Person;
use App\Models\People\PersonPhoto;
use App\Models\Registrations\Registration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\Caller;
use App\Support\Files\FilesSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Plugins\LocalDisk\LocalDiskStorage;
use Psr\Log\LoggerInterface;
use Tests\Feature\Registrations\RegistrationsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\People\ConcurrentPersonWrite;
use Tests\Support\Registrations\ConcurrentRegistration;

/**
 * A guarded write of a person's photo sent beside a write that first makes a row referring to the person and
 * then takes the person's row (docs/design.md API-26, MEM-14): a member's own registration for a paid class,
 * which writes the registration and then reads the member's credit under their ledger lock and their row.
 * Each runs in a process of its own. The photo's check takes the person's row first in its transaction, and
 * the photo's writer asks for no stronger lock of it afterwards, so the registration's share of the row,
 * taken as its registration was written, never stands in the photo's way, and the database ends neither.
 *
 * The photo runs its check and waits at a gate the test holds; the registration is let go and given a second
 * to write its row and reach the person's; then the gate opens. A writer that asked for the row more strongly
 * after the check would leave the two waiting on each other there.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PersonPhotoRacesTest extends RegistrationsTestCase
{
    /** How many times the meeting is run. */
    private const int ROUNDS = 3;

    /** The folder of plugins the store of files is read from, for the photo's process to read too. */
    private string $storageRoot;

    /** The public id of the store of files in use. */
    private string $storageId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->placeStorage();
    }

    public function test_a_photo_beside_a_registration_of_the_same_person_takes_turns(): void
    {
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $event = $this->membersClass(seats: 4, price: 2500);
            $member = $this->member();
            $session = $this->sessionOf($member);

            [$photo, $registered] = $this->meet(
                ['photo', [$member->public_id, $member->public_id, $session, $this->storageRoot, $this->storageId]],
                ConcurrentRegistration::command($member->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, '%s'),
            );

            $this->assertSame(['kept', 'registered'], [$photo, $registered]);
            $this->assertSame(1, $this->stored(PersonPhoto::class)->where('person_id', $member->id)->count());
            $this->assertSame(1, $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $member->id)->count());
        }
    }

    /**
     * A sign-in session of a person in which a second factor was just proven, by its public id.
     *
     * @param  Person  $person  The person.
     */
    private function sessionOf(Person $person): string
    {
        $caller = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Caller => $this->callers->caller($person));
        $this->assertNotNull($caller->signInSessionId);

        return $caller->signInSessionId->value;
    }

    /**
     * Run the guarded write to its check and hold it there, let the other go for a second, then let the
     * guarded one write, and give what each printed last.
     *
     * @param  array{0: string, 1: list<string>}  $guarded  The write held after its check, and what it is given.
     * @param  string  $beside  The `php -r` code of the write let go beside it, with `%s` where its gate goes.
     * @return array{0: string, 1: string}
     */
    private function meet(array $guarded, string $beside): array
    {
        $tail = bin2hex(random_bytes(4));
        [$startFirst, $startSecond, $write] = ["test.gate:photoFirst-{$tail}", "test.gate:photoSecond-{$tail}", "test.gate:photoWrite-{$tail}"];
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
        foreach ([ConcurrentPersonWrite::command($guarded[0], $guarded[1], $startFirst, $write), sprintf($beside, $startSecond)] as $code) {
            $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
            $started[] = [$process, $pipes];
        }
        $give->execute([$startFirst]);
        $this->assertSame("checked\n", fgets($started[0][1][1]), 'The photo did not pass its check.');
        $give->execute([$startSecond]);
        // The other is given a second to write its row and reach the person's, where it waits on the check's
        // lock. Only a failure of it, on its error stream, ends it sooner.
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

    /**
     * A copy of the local disk plugin under a name of its own, beside the test's payment plugins, writing to
     * a folder of the test's own, turned on as an admin would and named in the settings as the store in use.
     */
    private function placeStorage(): void
    {
        $name = 'Disk'.bin2hex(random_bytes(6));
        $this->storageRoot = $this->folders->root;
        $folder = sys_get_temp_dir().'/files-'.bin2hex(random_bytes(6));
        mkdir($folder, 0o700, true);
        mkdir($this->storageRoot.'/'.$name);
        $manifest = json_decode((string) file_get_contents(base_path('plugins/LocalDisk/manifest.json')), true, 16, JSON_THROW_ON_ERROR);
        $this->assertIsArray($manifest);
        file_put_contents($this->storageRoot.'/'.$name.'/manifest.json', json_encode([...$manifest, 'name' => $name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        // The folders and the registry were read before the store was placed beside the payment plugins.
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->storageRoot, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = $this->enable($name, PluginState::InUse, [LocalDiskStorage::FOLDER_SETTING => (string) realpath($folder)]);
        $this->storageId = $installed->id->value;
        $this->settings->set(FilesSettings::PLUGIN, $this->storageId);
    }
}
