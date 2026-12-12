<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HardwareType;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareService;
use App\Services\HardwareReleases\HardwareReleases;
use App\Support\ActedBy;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\Hardware\BuildingNetwork;
use Tests\Support\HardwareReleases\ConcurrentReleaseAct;
use Tests\Support\HardwareReleases\ReleaseFixture;
use Tests\Support\StaticSettings;

/**
 * Two acts on a release, or on the order for one, at the same moment, each in a process of its own,
 * released together from a gate (docs/design.md HW-15, API-28). An order and the removal of its release at
 * once end with the release gone and the piece ordered to run nothing, whichever came first: the order
 * done and then ended, or refused as naming no release. Two uploads of one version keep one release: two
 * programs, one is refused; one program sent twice, both are answered with the one release. Two orders for
 * one piece at once are each made, one after the other, and the piece keeps the later.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoReleaseActsAtOnceTest extends HardwareTestCase
{
    use LocalStorageInTest;

    protected StaticSettings $settings;

    /** The id of the storage plugin the test placed. */
    private string $pluginId;

    /** @var list<string> The versions this test made releases at. */
    private array $versions = [];

    /** @var list<string> The files of programs this test wrote, removed after it. */
    private array $files = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->swap(SettingsReader::class, $this->settings);
        BuildingNetwork::allowLoopback($this->address);
        foreach ([StoredFiles::class, HardwareService::class, HardwareResources::class] as $reads) {
            $this->app->forgetInstance($reads);
        }
        $this->useLocalStorageRoot();
        $this->pluginId = $this->placeLocalStorage()->id->value;
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->stored(HardwareRelease::class)->where('hardware_type', 'reader')->whereIn('version', $this->versions === [] ? [''] : $this->versions)->get() as $release) {
            $this->app->make(HardwareReleases::class)->remove($release);
        }
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_an_order_and_the_removal_of_its_release_at_once_leave_the_piece_ordered_to_run_nothing(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            $reader = $this->addReader($admin['headers']);
            $release = $this->release($this->version(), $this->program(), $admin['person']);

            $outcomes = $this->together([
                [ConcurrentReleaseAct::ORDER, ['hardwareId' => $reader['id'], 'releaseId' => $release->public_id, 'personId' => $admin['personId']]],
                [ConcurrentReleaseAct::REMOVE, ['releaseId' => $release->public_id]],
            ]);

            $this->assertContains($outcomes, [['done', 'done'], ['unknownReference', 'done']], 'The order is made and ended, or refused, round '.$round.'.');
            $this->assertFalse($this->stored(HardwareRelease::class)->whereKey($release->id)->exists());
            $this->assertNull($this->stored(Hardware::class)->where('public_id', $reader['id'])->value('release_id'), 'Round '.$round.'.');
        }
    }

    public function test_two_uploads_of_one_version_keep_one_release(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            $version = $this->version();
            $this->versions[] = $version;

            $outcomes = $this->together([
                [ConcurrentReleaseAct::UPLOAD, ['version' => $version, 'programFile' => $this->programFile($this->program()), 'personId' => $admin['personId']]],
                [ConcurrentReleaseAct::UPLOAD, ['version' => $version, 'programFile' => $this->programFile($this->program()), 'personId' => $admin['personId']]],
            ]);

            sort($outcomes);
            $made = $this->stored(HardwareRelease::class)->where('hardware_type', 'reader')->where('version', $version)->sole();
            $this->assertSame(['made '.$made->public_id, 'invalidArgument'], $outcomes, 'One program is kept, round '.$round.'.');
        }
    }

    public function test_one_upload_sent_twice_at_once_keeps_one_release_and_answers_both_with_it(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            $version = $this->version();
            $this->versions[] = $version;
            $file = $this->programFile($this->program());

            $outcomes = $this->together([
                [ConcurrentReleaseAct::UPLOAD, ['version' => $version, 'programFile' => $file, 'personId' => $admin['personId']]],
                [ConcurrentReleaseAct::UPLOAD, ['version' => $version, 'programFile' => $file, 'personId' => $admin['personId']]],
            ]);

            $made = $this->stored(HardwareRelease::class)->where('hardware_type', 'reader')->where('version', $version)->sole();
            $this->assertSame(['made '.$made->public_id, 'made '.$made->public_id], $outcomes, 'Round '.$round.'.');
        }
    }

    public function test_two_orders_for_one_piece_at_once_are_each_made_and_the_piece_keeps_one(): void
    {
        $admin = $this->manager();
        foreach (range(1, 3) as $round) {
            $reader = $this->addReader($admin['headers']);
            $first = $this->release($this->version(), $this->program(), $admin['person']);
            $second = $this->release($this->version(), $this->program(), $admin['person']);
            $before = $this->hardwareEntries($reader['id'], 'updated');

            $outcomes = $this->together([
                [ConcurrentReleaseAct::ORDER, ['hardwareId' => $reader['id'], 'releaseId' => $first->public_id, 'personId' => $admin['personId']]],
                [ConcurrentReleaseAct::ORDER, ['hardwareId' => $reader['id'], 'releaseId' => $second->public_id, 'personId' => $admin['personId']]],
            ]);

            $this->assertSame(['done', 'done'], $outcomes, 'Round '.$round.'.');
            $this->assertContains($this->stored(Hardware::class)->where('public_id', $reader['id'])->value('release_id'), [$first->id, $second->id]);
            $this->assertSame(2, $this->hardwareEntries($reader['id'], 'updated') - $before, 'An entry for each order, round '.$round.'.');
        }
    }

    /**
     * A reader's release kept through the service.
     *
     * @param  string  $version  Its version.
     * @param  string  $program  Its program's bytes.
     * @param  Person  $by  Who uploads it.
     */
    private function release(string $version, string $program, Person $by): HardwareRelease
    {
        $this->versions[] = $version;
        $file = new \SplTempFileObject;
        $file->fwrite($program);
        $file->rewind();
        $kept = DB::transaction(fn (): mixed => $this->app->make(HardwareReleases::class)->add(HardwareType::Reader, $version, $file, ActedBy::person($by)));
        $this->assertIsArray($kept);

        return $kept[0];
    }

    /**
     * A version of the test's own.
     */
    private function version(): string
    {
        return '6.'.random_int(1, 999_999_999).'.'.random_int(1, 999);
    }

    /**
     * A program of the test's own.
     */
    private function program(): string
    {
        return ReleaseFixture::program().random_bytes(64);
    }

    /**
     * A file of the test's own that holds a program, for a process to read.
     *
     * @param  string  $program  Its bytes.
     */
    private function programFile(string $program): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'release');
        file_put_contents($path, $program);
        $this->files[] = $path;

        return $path;
    }

    /**
     * Run acts at once, each in a process of its own, released from one gate.
     *
     * @param  list<array{0: string, 1: array<string, string>}>  $acts  Each act and what it acts on.
     * @return list<string> What each printed, in the order of the acts.
     */
    private function together(array $acts): array
    {
        $gate = 'test.gate:release-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $running = [];
        foreach ($acts as [$act, $subject]) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentReleaseAct::command($gate, $act, [...$subject, 'pluginsRoot' => $this->localStorageRoot, 'pluginId' => $this->pluginId])],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'An act did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($running as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "An act failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }

        return $outcomes;
    }
}
