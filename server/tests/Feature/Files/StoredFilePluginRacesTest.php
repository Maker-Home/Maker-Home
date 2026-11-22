<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Models\Files\StoredFile;
use App\Services\Files\StoredFiles;
use App\Support\Files\FilesSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Integrations\ConcurrentPluginHold;

/**
 * A file kept and Disable of the storage plugin it goes to, sent at one moment (docs/design.md INT-15,
 * SEC-17): once the put is answered the keep reads the plugin's row under a shared lock, before it writes
 * the file's record, and Disable locks it for update before its checks. A Disable that comes first holds
 * the keep until it commits, and the keep is then refused and writes no record; a keep that comes first
 * holds Disable, which then counts the file and is refused. Two writes that hold the plugin at once do not
 * wait on each other. The Disable runs in a process of its own, whose settings name a second store for new
 * files, so the file alone depends on the test's store. Where the keep comes first, the file's record
 * that names the plugin would make Disable wait by itself, so that one test shows the outcome and does not
 * hold the shared lock alone: the refund's and the checkout's races tests do.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class StoredFilePluginRacesTest extends FilesTestCase
{
    public function test_a_file_kept_while_its_plugin_is_disabled_waits_and_is_refused(): void
    {
        $person = $this->people->person();
        $disable = new ConcurrentPluginHold($this->work('disableHeld') + ['watch' => (int) DB::scalar('SELECT pg_backend_pid()')]);
        $disable->ready();
        $this->assertSame("held\n", $disable->line(), 'Disable was refused.');

        $answer = $this->keep(self::PICTURES, $person, $this->picture());

        [$said, $errors, $exit] = $disable->finish();
        $this->assertSame([0, '', 'waited'], [$exit, $errors, $said], 'The keep waited for Disable.');
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame('unavailable', $answer->code->value);
        $this->assertSame(0, DB::table('stored_files')->where('purpose', self::PICTURES)->where('owner_id', $person->id)->count(), 'No record stands on a plugin that is off.');
    }

    public function test_a_disable_sent_while_a_file_is_kept_waits_and_is_refused(): void
    {
        $person = $this->people->person();
        DB::beginTransaction();
        try {
            $this->assertInstanceOf(StoredFile::class, $this->app->make(StoredFiles::class)->keep(self::PICTURES, $person, $this->stream($this->picture())));
            $disable = new ConcurrentPluginHold($this->work('disable'));
            $waited = ConcurrentPluginHold::waitsOnALock(DB::connection(), $disable->ready());
            DB::commit();
            [$said, $errors, $exit] = $disable->finish();
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }

        $this->assertTrue($waited, 'Disable waited for the keep.');
        $this->assertSame([0, ''], [$exit, $errors]);
        $this->assertSame("stillDependedOn\nThe {$this->storage->name()} plugin cannot be disabled yet: It keeps 1 stored files, which are opened there.", $said);
        $this->assertSame(1, DB::table('stored_files')->where('purpose', self::PICTURES)->where('owner_id', $person->id)->count());
    }

    public function test_two_holds_of_the_plugin_at_once_do_not_wait_on_each_other(): void
    {
        $person = $this->people->person();
        $hold = new ConcurrentPluginHold($this->work('hold'));
        $hold->ready();
        $this->assertSame("on\n", $hold->line());

        $answer = $this->keep(self::PICTURES, $person, $this->picture());

        $hold->release();
        [$said, $errors, $exit] = $hold->finish();
        $this->assertSame([0, '', 'released'], [$exit, $errors, $said], 'The keep did not wait for the other hold.');
        $this->assertInstanceOf(StoredFile::class, $answer);
    }

    /**
     * What the other process does about the test's store, with its settings naming a second store for new
     * files, placed now.
     *
     * @param  string  $work  Which work.
     * @return array{work: string, folders: list<string>, pluginId: string, settings: array<string, string>}
     */
    private function work(string $work): array
    {
        $other = $this->placeStorage($this->newFolder('otherFiles'));

        return ['work' => $work, 'folders' => [$this->pluginRoot], 'pluginId' => $this->storage->id->value, 'settings' => [FilesSettings::PLUGIN => $other->id->value]];
    }
}
