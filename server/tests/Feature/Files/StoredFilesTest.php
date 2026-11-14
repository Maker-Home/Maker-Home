<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\FileRefusalReason;
use App\Enums\Files\StoredFileType;
use App\Enums\Integrations\ProviderState;
use App\Models\Files\StoredFile;
use App\Services\Files\StoredFiles;
use App\Support\Files\EncryptedFileWriter;
use App\Support\Files\FileRefused;
use App\Support\Files\FilesSettings;
use App\Support\Files\OpenedFile;
use App\Support\Files\StoredFileDownload;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\OpenedFiles;
use Tests\Support\Files\OpenStoredFile;

/**
 * Files kept and opened through the record they belong to (docs/design.md SEC-17, SEC-62, CNT-3, section
 * 6.2): a file is kept at the storage provider the setting names, with its type decided from its bytes
 * and its size held to its purpose; a file whose bytes are not of a type its purpose takes, one too large
 * and an empty one are refused and nothing of them is kept; a file is reached only through its own record
 * and purpose; a purpose that asks is kept encrypted, so no byte of it lies on the disk as it was sent; a
 * download says it must not be stored and is an attachment; a change that rolls back keeps nothing; a
 * removal takes the file off the disk once it commits and not before; and a file an operation kept is
 * opened by a job a worker runs.
 */
final class StoredFilesTest extends FilesTestCase
{
    public function test_a_file_is_kept_at_the_named_provider_and_opened_through_its_record(): void
    {
        $person = $this->people->person();
        $bytes = $this->picture(200_000);

        $file = $this->kept(self::PICTURES, $person, $bytes);
        $opened = $this->app->make(StoredFiles::class)->open(self::PICTURES, $person, $file->public_id);

        $this->assertSame([self::PICTURES, $person->id, StoredFileType::Png, strlen($bytes), hash('sha256', $bytes), $this->storage->recordId], [$file->purpose, $file->owner_id, $file->file_type, $file->size_bytes, $file->sha256, $file->provider_id]);
        $this->assertNull($file->encrypted_key);
        $this->assertSame([$file->location], $this->folderFiles());
        $this->assertSame($bytes, file_get_contents($this->folder.'/'.$file->location), 'A purpose kept as it is lies on the disk as it was sent.');
        $this->assertInstanceOf(OpenedFile::class, $opened);
        $this->assertSame($bytes, $opened->contents());
        $this->assertSame(StoredFileType::Png, $opened->type);
    }

    public function test_a_file_whose_content_is_not_a_type_its_purpose_takes_is_refused_and_nothing_is_kept(): void
    {
        $person = $this->people->person();
        $before = DB::table('stored_files')->count();

        $page = $this->keep(self::PICTURES, $person, '<html><script>alert(1)</script></html>');
        $pdf = $this->keep(self::PICTURES, $person, '%PDF-1.7 '.random_bytes(64));

        foreach ([$page, $pdf] as $refused) {
            $this->assertInstanceOf(FileRefused::class, $refused);
            $this->assertSame(FileRefusalReason::TypeNotTaken, $refused->reason);
            $this->assertSame(RefusalCode::FileRefused, $refused->refusal()->code);
        }
        $this->assertSame($before, DB::table('stored_files')->count());
        $this->assertSame([], $this->folderFiles());
    }

    public function test_a_file_too_large_for_its_purpose_and_an_empty_one_are_refused_and_nothing_is_kept(): void
    {
        $person = $this->people->person();

        $large = $this->keep(self::PICTURES, $person, $this->picture(self::PICTURE_LIMIT + 1));
        $limit = $this->keep(self::PICTURES, $person, $this->picture(self::PICTURE_LIMIT));
        $empty = $this->keep(self::PICTURES, $person, '');

        $this->assertInstanceOf(FileRefused::class, $large);
        $this->assertSame(FileRefusalReason::TooLarge, $large->reason);
        $this->assertInstanceOf(StoredFile::class, $limit, 'A file of exactly the largest size is taken.');
        $this->assertInstanceOf(FileRefused::class, $empty);
        $this->assertSame(FileRefusalReason::Empty, $empty->reason);
        $this->assertSame([$limit->location], $this->folderFiles());
    }

    public function test_a_file_is_not_found_through_another_record_or_another_purpose(): void
    {
        $owner = $this->people->person();
        $other = $this->people->person();
        $file = $this->kept(self::PICTURES, $owner, $this->picture());
        $files = $this->app->make(StoredFiles::class);

        $throughOther = $files->open(self::PICTURES, $other, $file->public_id);
        $otherPurpose = $files->open(self::PAPERS, $owner, $file->public_id);
        $removedThroughOther = DB::transaction(static fn (): true|Refusal => $files->remove(self::PICTURES, $other, $file->public_id));

        foreach ([$throughOther, $otherPurpose, $removedThroughOther] as $answer) {
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::NotFound, $answer->code);
        }
        $this->assertSame([], $files->of(self::PICTURES, $other));
        $this->assertSame([$file->public_id], array_map(static fn (StoredFile $one): string => $one->public_id, $files->of(self::PICTURES, $owner)));
        $this->assertTrue(DB::table('stored_files')->where('id', $file->id)->exists(), 'A removal through another record removes nothing.');
    }

    public function test_a_purpose_kept_encrypted_leaves_nothing_on_the_disk_as_it_was_sent_and_opens_whole(): void
    {
        $person = $this->people->person();
        $text = str_repeat("A signed paper, line after line, with é and 漢字.\n", 4000);

        $file = $this->kept(self::PAPERS, $person, $text);
        $opened = $this->app->make(StoredFiles::class)->open(self::PAPERS, $person, $file->public_id);
        $onDisk = (string) file_get_contents($this->folder.'/'.$file->location);

        $this->assertSame(StoredFileType::Text, $file->file_type);
        $this->assertStringStartsWith('{enc:', (string) $file->encrypted_key);
        $this->assertStringStartsWith(EncryptedFileWriter::MAGIC, $onDisk);
        $this->assertStringNotContainsString('A signed paper', $onDisk);
        $this->assertSame([strlen($onDisk), hash('sha256', $onDisk)], [$file->kept_size_bytes, $file->kept_sha256]);
        $this->assertInstanceOf(OpenedFile::class, $opened);
        $this->assertSame($text, $opened->contents());
    }

    public function test_a_download_says_it_must_not_be_stored_and_is_sent_as_an_attachment(): void
    {
        $person = $this->people->person();
        $bytes = $this->picture(150_000);
        $file = $this->kept(self::PICTURES, $person, $bytes);

        $download = $this->app->make(StoredFiles::class)->download(self::PICTURES, $person, $file->public_id, 'My picture');
        $this->assertInstanceOf(StoredFileDownload::class, $download);
        $response = $download->toResponse(request());
        ob_start();
        $response->sendContent();
        $body = (string) ob_get_clean();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('attachment; filename="My picture.png"', $response->headers->get('Content-Disposition'));
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertSame((string) strlen($bytes), $response->headers->get('Content-Length'));
        $this->assertSame($bytes, $body);
    }

    public function test_a_change_that_rolls_back_keeps_no_file_and_no_record(): void
    {
        $person = $this->people->person();
        $files = $this->app->make(StoredFiles::class);
        $before = DB::table('stored_files')->count();

        $failure = null;
        try {
            DB::transaction(function () use ($files, $person): void {
                $kept = $files->keep(self::PICTURES, $person, $this->stream($this->picture()));
                $this->assertInstanceOf(StoredFile::class, $kept);
                $this->assertCount(1, $this->folderFiles(), 'The file is at the provider while the change runs.');

                throw new \RuntimeException('The change fails after the file was kept.');
            });
        } catch (\RuntimeException $failed) {
            $failure = $failed->getMessage();
        }

        $this->assertSame('The change fails after the file was kept.', $failure);
        $this->assertSame($before, DB::table('stored_files')->count());
        $this->assertSame([], $this->folderFiles());
    }

    public function test_a_removed_file_leaves_the_disk_once_its_change_commits_and_a_removal_rolled_back_leaves_it(): void
    {
        $person = $this->people->person();
        $files = $this->app->make(StoredFiles::class);
        $kept = $this->kept(self::PICTURES, $person, $this->picture());
        $stays = $this->kept(self::PICTURES, $person, $this->picture());

        try {
            DB::transaction(static function () use ($files, $person, $stays): void {
                $files->remove(self::PICTURES, $person, $stays->public_id);

                throw new \RuntimeException('The change fails after the removal.');
            });
        } catch (\RuntimeException $failed) {
            $this->assertSame('The change fails after the removal.', $failed->getMessage());
        }
        $removed = DB::transaction(static fn (): true|Refusal => $files->remove(self::PICTURES, $person, $kept->public_id));
        $beforeWorker = $this->folderFiles();
        $taken = $this->workAll();

        $this->assertTrue($removed);
        $this->assertFalse(DB::table('stored_files')->where('id', $kept->id)->exists());
        $this->assertContains($kept->location, $beforeWorker, 'The file stays on the disk until the job runs.');
        $this->assertSame(1, $taken, 'The rolled-back removal pushed no job.');
        $this->assertSame([$stays->location], $this->folderFiles());
        $this->assertInstanceOf(OpenedFile::class, $files->open(self::PICTURES, $person, $stays->public_id));
    }

    public function test_a_file_kept_by_an_operation_is_opened_by_a_job(): void
    {
        $person = $this->people->person();
        $opened = new OpenedFiles;
        $this->app->instance(OpenedFiles::class, $opened);
        $bytes = str_repeat("A paper a job reads.\n", 100);
        $files = $this->app->make(StoredFiles::class);
        $jobs = $this->app->make(Dispatcher::class);

        $file = DB::transaction(function () use ($files, $jobs, $person, $bytes): StoredFile {
            $file = $files->keep(self::PAPERS, $person, $this->stream($bytes));
            $this->assertInstanceOf(StoredFile::class, $file);
            $jobs->dispatch((new OpenStoredFile(self::PAPERS, $person->public_id, $file->public_id))->onQueue($this->queue));

            return $file;
        });
        $this->workAll();

        $this->assertSame([$file->public_id => $bytes], $opened->read);
    }

    public function test_no_file_is_kept_while_the_named_provider_is_not_in_use_or_none_is_named_among_several(): void
    {
        $person = $this->people->person();
        $second = $this->placeStorage($this->newFolder('second'));

        $this->settings->set(FilesSettings::PROVIDER, '');
        $several = $this->keep(self::PICTURES, $person, $this->picture());
        $this->settings->set(FilesSettings::PROVIDER, $this->storage->id->value);
        $this->assertInstanceOf(InstalledProvider::class, $this->changeState($second, ProviderState::Off));
        $closed = $this->changeState($this->storage, ProviderState::Closing);
        $this->settings->set(FilesSettings::PROVIDER, $second->id->value);
        $named = $this->keep(self::PICTURES, $person, $this->picture());

        $this->assertInstanceOf(Refusal::class, $several);
        $this->assertSame(RefusalCode::Unavailable, $several->code);
        $this->assertStringContainsString('More than one storage provider is in use', $several->message);
        $this->assertInstanceOf(Refusal::class, $closed, 'The provider the setting names is not wound down.');
        $this->assertSame(RefusalCode::StillDependedOn, $closed->code);
        $this->assertInstanceOf(Refusal::class, $named);
        $this->assertSame(RefusalCode::Unavailable, $named->code);
        $this->assertSame([], $this->folderFiles());
    }

    public function test_a_provider_that_keeps_a_file_is_not_switched_off_and_its_files_still_open_while_it_winds_down(): void
    {
        $person = $this->people->person();
        $file = $this->kept(self::PICTURES, $person, $this->picture());
        $second = $this->placeStorage($this->newFolder('second'));
        $this->settings->set(FilesSettings::PROVIDER, $second->id->value);
        $files = $this->app->make(StoredFiles::class);

        $historyOnly = $this->changeState($this->storage, ProviderState::HistoryOnly);
        $opened = $this->app->make(StoredFiles::class)->open(self::PICTURES, $person, $file->public_id);
        $off = $this->changeState($this->storage, ProviderState::Off);
        DB::transaction(static fn (): true|Refusal => $files->remove(self::PICTURES, $person, $file->public_id));
        $this->workAll();
        $offOnceEmpty = $this->changeState($this->storage, ProviderState::Off);

        $this->assertInstanceOf(InstalledProvider::class, $historyOnly);
        $this->assertInstanceOf(OpenedFile::class, $opened, 'A provider kept for history still gives its files back.');
        $this->assertInstanceOf(Refusal::class, $off);
        $this->assertSame(RefusalCode::StillDependedOn, $off->code);
        $this->assertStringContainsString('It keeps 1 stored files', $off->message);
        $this->assertSame([], $this->folderFiles(), 'A provider kept for history still lets a removed file go.');
        $this->assertInstanceOf(InstalledProvider::class, $offOnceEmpty);
    }

    /**
     * Let a worker take every job of this test's queue that is due now, until none is.
     *
     * @return int How many it took.
     */
    private function workAll(): int
    {
        $taken = 0;
        while (DB::table('jobs')->where('queue', $this->queue)->whereNull('reserved_at')->count() > 0) {
            [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->queue, '--once' => true, '--sleep' => 0, '--tries' => 0]);
            $this->assertSame(0, $exitCode, $output);
            $taken++;
            $this->assertLessThan(20, $taken, 'The queue drains.');
        }
        // The worker forgets who was acting once its job is done; the test acts on.
        $this->actors->actAs(FakeActorContext::person());

        return $taken;
    }
}
