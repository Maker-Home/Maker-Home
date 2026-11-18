<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Contracts\People\PersonMerger;
use App\Contracts\RandomSource;
use App\Contracts\Settings\ReencryptableStore;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\Files\StoredFileKeys;
use App\Services\Files\StoredFiles;
use App\Support\Files\OpenedFile;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\StoredSecret;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The stored file as a record (docs/design.md AUD-9, R51, MEM-14, SEC-64): its table passes the audit
 * census, every change of it is in the audit trail with its key withheld, a merge of two people gives
 * the person kept the merged person's files, and a file's own key is encrypted again under a replaced
 * master key while the file itself is not touched and still opens.
 */
final class StoredFileRecordsTest extends FilesTestCase
{
    public function test_the_stored_file_declares_every_column_and_reference_and_its_table_acts_on_nothing(): void
    {
        $this->assertContains(StoredFile::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([StoredFile::class]));
        $this->assertContains('stored_files', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['stored_files']));
    }

    public function test_keeping_a_file_is_in_the_audit_trail_and_its_key_is_not(): void
    {
        $file = $this->kept(self::PAPERS, $this->people->person(), '%PDF-1.7 '.random_bytes(256));

        $entry = DB::table('audit_entries')->where('record_public_id', $file->public_id)->orderByDesc('sequence')->first();

        $this->assertNotNull($entry);
        $this->assertSame('storedFile', $entry->record_type);
        $this->assertStringNotContainsString((string) $file->encrypted_key, (string) json_encode($entry));
    }

    public function test_a_merge_gives_the_person_kept_the_merged_persons_files(): void
    {
        $kept = $this->people->person();
        $merged = $this->people->person();
        $theirs = $this->kept(self::PICTURES, $merged, $this->picture());
        $own = $this->kept(self::PICTURES, $kept, $this->picture());

        $answer = $this->app->make(PersonMerger::class)->merge($kept, $merged);

        $this->assertInstanceOf(Person::class, $answer);
        $files = $this->app->make(StoredFiles::class);
        $this->assertSame([$theirs->public_id, $own->public_id], array_map(static fn (StoredFile $file): string => $file->public_id, $files->of(self::PICTURES, $kept)));
        $this->assertInstanceOf(OpenedFile::class, $files->open(self::PICTURES, $kept, $theirs->public_id));
        $this->assertSame(0, DB::table('stored_files')->where('purpose', self::PICTURES)->where('owner_id', $merged->id)->count());
    }

    public function test_a_files_own_key_is_encrypted_again_under_a_replaced_master_key_and_the_file_still_opens(): void
    {
        $random = $this->app->make(RandomSource::class);
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $person = $this->people->person();
        $bytes = str_repeat("A paper kept under the first key.\n", 50);
        $this->useKeyring(new Keyring($retired, [], $random));
        $file = $this->kept(self::PAPERS, $person, $bytes);
        $onDisk = (string) file_get_contents($this->folder.'/'.$file->location);
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $keys = $this->app->make(StoredFileKeys::class);

        $named = array_map(static fn (StoredSecret $secret): string => $secret->id, iterator_to_array($keys->underOldKeys(), false));
        $again = DB::transaction(static fn (): bool => $keys->reencrypt(new StoredSecret($file->public_id, '{enc:7.1}')));
        $twice = DB::transaction(static fn (): bool => $keys->reencrypt(new StoredSecret($file->public_id, '{enc:7.1}')));
        $this->useKeyring(new Keyring($current, [], $random));
        $opened = $this->app->make(StoredFiles::class)->open(self::PAPERS, $person, $file->public_id);

        $this->assertContains($file->public_id, $named);
        $this->assertTrue($again);
        $this->assertFalse($twice, 'A key under the current keys is not encrypted again.');
        $this->assertStringStartsWith('{enc:8.1}', (string) DB::table('stored_files')->where('id', $file->id)->value('encrypted_key'));
        $this->assertSame($onDisk, file_get_contents($this->folder.'/'.$file->location), 'The file itself is not rewritten.');
        $this->assertInstanceOf(OpenedFile::class, $opened);
        $this->assertSame($bytes, $opened->contents(), 'It opens with the current master key alone.');
    }

    public function test_the_files_keys_are_a_store_that_encrypts_again_and_names_its_column(): void
    {
        $stores = array_values(array_filter($this->app->make(ReencryptableStores::class)->all(), static fn (ReencryptableStore $store): bool => $store instanceof StoredFileKeys));

        $this->assertCount(1, $stores);
        $this->assertTrue($stores[0]->canReencrypt());
        $this->assertSame(['stored_files.encrypted_key'], $stores[0]->reaches());
    }

    /**
     * Run on a keyring of the test's own from here on: what holds the keyring is made again.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->app->instance(Keyring::class, $keyring);
        // The store holds the keyring it was made with, so it is made again on this one.
        $this->app->forgetInstance(StoredFiles::class);
        $this->app->forgetInstance(StoredFileKeys::class);
    }
}
