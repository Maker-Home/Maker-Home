<?php

declare(strict_types=1);

namespace Tests\Feature\Hardware;

use App\Contracts\ActorContext;
use App\Contracts\RandomSource;
use App\Contracts\Settings\ReencryptableStore;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\FileRefusalReason;
use App\Enums\WorkingTable;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Files\StoredFiles;
use App\Services\Hardware\HardwareService;
use App\Services\HardwareReleases\HardwareReleaseKeys;
use App\Services\HardwareReleases\HardwareReleases;
use App\Services\HardwareReleases\HardwareReleaseStatements;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\ActedBy;
use App\Support\Audit\AuditPathViolation;
use App\Support\Files\FileRefused;
use App\Support\HardwareReleases\ReleaseStatement;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use Carbon\CarbonImmutable;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Files\LocalStorageInTest;
use Tests\Support\FixedRandomSource;
use Tests\Support\HardwareReleases\ReleaseFixture;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\Support\TableText;
use Tests\TestCase;

/**
 * The releases hardware takes and the key they are signed with (docs/design.md HW-15, SEC-4, SEC-17,
 * SEC-64). The command prints the public key a reader installs, and the server's statements are, byte for
 * byte, those the reader's own signing tool made from the same seed, forward and going back; a key in
 * place is kept unless replaced; a statement is made only for the release a piece is ordered to run and is
 * signed only where its type has a key; the seed is in no log line, audit entry or job, and a replaced
 * master key encrypts it again; a type holds one release at each version as the reader orders them; a
 * program is an ELF file; a release is never changed, and removing it ends every order that names it.
 *
 * Each test leaves no release and no key behind, since the run's database is shared by the tests after it.
 */
final class HardwareReleasesTest extends TestCase
{
    use LocalStorageInTest;

    protected StaticSettings $settings;

    protected PublicIdGenerator $ids;

    private Person $person;

    private MemoryLogger $log;

    /** @var list<HardwareRelease> The releases this test made, removed after it. */
    private array $made = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $this->person = $this->app->make(PersonFixture::class)->person();
        $this->forgetKey();
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->made as $release) {
            if (DB::table('hardware_releases')->where('id', $release->id)->exists()) {
                $this->app->make(HardwareReleases::class)->remove($release);
            }
        }
        $this->forgetKey();
        parent::tearDown();
    }

    public function test_the_public_key_printed_and_both_statements_are_the_readers_own_byte_for_byte(): void
    {
        [$code, $printed] = $this->makeKey(ReleaseFixture::seed());
        $forward = $this->release('0.4.0');
        $back = $this->release('0.3.0');
        $statements = $this->app->make(HardwareReleaseStatements::class);

        $this->assertSame(0, $code);
        $this->assertStringEndsWith("\n".ReleaseFixture::file('release.pub'), $printed, 'The block printed is release.pub as the reader installs it.');
        $this->assertSame(ReleaseFixture::file('forward.statement'), $statements->of($forward, $this->ordered($forward, null)));
        $this->assertSame(ReleaseFixture::file('back.statement'), $statements->of($back, $this->ordered($back, '0.4.0')));
    }

    public function test_back_from_is_copied_as_the_order_wrote_it(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $back = $this->release('0.3.0');

        $statement = $this->app->make(HardwareReleaseStatements::class)->of($back, $this->ordered($back, '0.04'));

        $this->assertIsString($statement);
        $this->assertStringContainsString("\nbackFrom 0.04\nsignature ", $statement);
    }

    public function test_a_back_from_kept_that_is_not_one_makes_a_statement_that_moves_forward(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $back = $this->release('0.3.0');
        $statements = $this->app->make(HardwareReleaseStatements::class);

        foreach (['0.2.0', '0.3', 'next', ''] as $kept) {
            $statement = $statements->of($back, $this->ordered($back, $kept));

            $this->assertIsString($statement, $kept);
            $this->assertStringNotContainsString('backFrom', $statement, $kept);
        }
    }

    public function test_making_and_replacing_a_key_is_logged_with_its_type_and_public_key(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $this->runCommand('mh:hardware:make-release-key', ['--type' => 'reader', '--replace' => true]);
        $replaced = $this->app->make(HardwareReleaseKeys::class)->publicKey(HardwareType::Reader);
        $this->assertNotNull($replaced);

        $noted = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => str_starts_with($entry['message'], 'A release key was')));
        $this->assertSame([
            ['info', 'A release key was made.', ['hardwareType' => 'reader', 'publicKey' => 'A6EHv/POEL4dcN0Y50vAmWfk1jCbpQ1fHdyGZBJVMbg=']],
            ['info', 'A release key was replaced.', ['hardwareType' => 'reader', 'publicKey' => explode("\n", $replaced)[1]]],
        ], array_map(static fn (array $entry): array => [$entry['level'], $entry['message'], $entry['context']], $noted));
        $this->assertStringContainsString('A6EHv/POEL4dcN0Y50vAmWfk1jCbpQ1fHdyGZBJVMbg=', ReleaseFixture::file('release.pub'));
    }

    public function test_the_keys_refuse_a_type_that_takes_no_releases_and_a_statement_of_another_type(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $keys = $this->app->make(HardwareReleaseKeys::class);
        $statement = new ReleaseStatement('makerhome-reader release', '0.4.0', 10, str_repeat('0', 64), null);
        $refused = [];
        foreach ([
            static fn (): bool => $keys->exists(HardwareType::WallDisplay),
            static fn (): bool => $keys->make(HardwareType::WallDisplay),
            static fn (): ?string => $keys->publicKey(HardwareType::CheckInTablet),
            static fn (): ?string => $keys->sign(HardwareType::WallDisplay, $statement),
            static fn (): ?string => $keys->sign(HardwareType::Reader, new ReleaseStatement('makerhome-wallDisplay release', '0.4.0', 10, str_repeat('0', 64), null)),
        ] as $at => $call) {
            try {
                $call();
            } catch (\LogicException) {
                $refused[] = $at;
            }
        }

        $this->assertSame([0, 1, 2, 3, 4], $refused);
        $this->assertIsString($keys->sign(HardwareType::Reader, $statement));
    }

    public function test_a_release_uploaded_by_an_integration_key_records_the_key(): void
    {
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace], null, null, $this->person->publicId()));

        $kept = $this->app->make(HardwareReleases::class)->add(HardwareType::Reader, '0.4.0', $this->program(ReleaseFixture::program()), ActedBy::key($made->key));

        $this->assertIsArray($kept);
        $this->made[] = $kept[0];
        $this->assertSame([null, $made->key->id], [$kept[0]->uploaded_by_person_id, $kept[0]->uploaded_by_integration_key_id]);
    }

    public function test_a_statement_of_a_release_whose_program_is_gone_is_not_found(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $forward = $this->release('0.4.0');
        $piece = $this->ordered($forward, null);
        DB::transaction(fn (): int => $this->app->make(StoredFiles::class)->removeAllOf(HardwareReleases::PURPOSE, $forward));

        $refused = $this->app->make(HardwareReleaseStatements::class)->of($forward, $piece);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NotFound, $refused->code);
    }

    public function test_a_key_in_place_is_kept_unless_replaced_and_replacing_says_each_reader_is_visited(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $keys = $this->app->make(HardwareReleaseKeys::class);

        [$refusedCode, $refused] = $this->runCommand('mh:hardware:make-release-key', ['--type' => 'reader']);
        $kept = $keys->publicKey(HardwareType::Reader);
        [$replacedCode, $replaced] = $this->runCommand('mh:hardware:make-release-key', ['--type' => 'reader', '--replace' => true]);

        $this->assertSame(0, $refusedCode, 'Nothing went wrong: a key is in place.');
        $this->assertStringContainsString('in place already and was not replaced', $refused);
        $this->assertStringContainsString("\n".ReleaseFixture::file('release.pub').'--replace makes a new one, and replacing it means a visit to each reader', $refused, 'The public key in place is printed, as a new one is.');
        $this->assertSame(ReleaseFixture::file('release.pub'), $kept, 'A key in place is left as it is.');
        $this->assertSame(0, $replacedCode);
        $this->assertStringContainsString('Install this public key on each reader by hand', $replaced);
        $replacement = $keys->publicKey(HardwareType::Reader);
        $this->assertNotNull($replacement);
        $this->assertNotSame(ReleaseFixture::file('release.pub'), $replacement);
        $this->assertStringEndsWith("\n".$replacement, $replaced);
    }

    public function test_a_statement_after_the_key_is_replaced_is_signed_with_the_new_key(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $forward = $this->release('0.4.0');
        $piece = $this->ordered($forward, null);
        $this->runCommand('mh:hardware:make-release-key', ['--type' => 'reader', '--replace' => true]);

        $statement = $this->app->make(HardwareReleaseStatements::class)->of($forward, $piece);

        $this->assertIsString($statement);
        $this->assertNotSame(ReleaseFixture::file('forward.statement'), $statement);
        $this->assertSame(strstr(ReleaseFixture::file('forward.statement'), 'signature ', true), strstr($statement, 'signature ', true), 'Only the signature differs.');
    }

    public function test_a_type_that_takes_no_releases_has_no_key(): void
    {
        foreach ([['--type' => 'wallDisplay'], ['--type' => 'checkInTablet'], ['--type' => 'door'], []] as $given) {
            [$code, $printed] = $this->runCommand('mh:hardware:make-release-key', $given);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('Say which type of hardware with --type: reader.', $printed);
        }
        $this->assertSame(0, $this->app->make(WorkingStore::class)->table(WorkingTable::HardwareReleaseKeys)->count());
    }

    public function test_a_statement_is_made_only_for_the_release_a_piece_of_its_type_is_ordered_to_run(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $forward = $this->release('0.4.0');
        $back = $this->release('0.3.0');
        $orderedForward = $this->ordered($forward, null);
        $statements = $this->app->make(HardwareReleaseStatements::class);
        $neverOrdered = $this->piece();
        $display = $this->piece(HardwareType::WallDisplay);
        $display->fill(['release_id' => $forward->id, 'release_ordered_at' => CarbonImmutable::now()]);
        DB::transaction(static fn (): bool => $display->save());

        foreach ([$statements->of($back, $orderedForward), $statements->of($forward, $neverOrdered), $statements->of($forward, $display)] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::NotFound, $refused->code);
        }
    }

    public function test_with_no_key_no_statement_is_signed(): void
    {
        $forward = $this->release('0.4.0');

        $refused = $this->app->make(HardwareReleaseStatements::class)->of($forward, $this->ordered($forward, null));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertNull($this->app->make(HardwareReleaseKeys::class)->publicKey(HardwareType::Reader));
    }

    public function test_the_seed_is_in_no_log_line_audit_entry_job_or_answer_and_is_kept_only_sealed(): void
    {
        [, $printed] = $this->makeKey(ReleaseFixture::seed());
        $forward = $this->release('0.4.0');
        $statement = $this->app->make(HardwareReleaseStatements::class)->of($forward, $this->ordered($forward, null));
        $this->assertIsString($statement);
        $sealed = (string) $this->app->make(WorkingStore::class)->table(WorkingTable::HardwareReleaseKeys)->where('hardware_type', 'reader')->value('encrypted_seed');

        $this->assertStringStartsWith('{enc:', $sealed);
        foreach ([bin2hex(ReleaseFixture::seed()), base64_encode(ReleaseFixture::seed())] as $marker) {
            $this->assertFalse(TableText::anyHolds(['audit_entries', 'audit_sensitive_values', 'jobs', 'hardware_release_keys'], $marker));
            $this->assertStringNotContainsString($marker, json_encode($this->log->entries(), JSON_THROW_ON_ERROR));
            $this->assertStringNotContainsString($marker, $printed.$statement);
        }
    }

    public function test_a_replaced_master_key_encrypts_the_seed_again_and_the_key_signs_as_before(): void
    {
        $this->makeKey(ReleaseFixture::seed());
        $random = $this->app->make(RandomSource::class);
        $retired = MasterKey::fromText((string) config('app.keyring.master_key'));
        $current = MasterKey::fromText(($retired->version + 1).':'.bin2hex(random_bytes(MasterKey::BYTES)));
        $working = $this->app->make(WorkingStore::class);

        $keys = new HardwareReleaseKeys($working, new Keyring($current, [$retired], $random), $random, $this->log);
        $listed = $keys->underOldKeys();
        $this->assertCount(1, $listed, 'The seed under the retired master key is listed to be encrypted again.');
        $this->assertSame('reader', $listed[0]->id);
        $this->assertTrue($keys->reencrypt($listed[0]));
        $this->assertSame([], $keys->underOldKeys());
        $this->assertFalse($keys->reencrypt($listed[0]), 'A seed under the current key is left as it is.');
        $afterwards = new HardwareReleaseKeys($working, new Keyring($current, [], $random), $random, $this->log);

        $this->assertSame(ReleaseFixture::file('release.pub'), $afterwards->publicKey(HardwareType::Reader), 'The pair opens with the current master key alone, as it was.');
        $this->assertContains('Hardware release signing keys', array_map(static fn (ReencryptableStore $store): string => $store->name(), $this->app->make(ReencryptableStores::class)->all()));
    }

    public function test_a_type_holds_one_release_at_each_version_as_the_reader_orders_them(): void
    {
        $this->release('0.4.0');
        $files = DB::table('stored_files')->where('purpose', HardwareReleases::PURPOSE)->count();

        $refused = $this->app->make(HardwareReleases::class)->add(HardwareType::Reader, '0.4', $this->program(ReleaseFixture::program()), ActedBy::person($this->person));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Malformed, $refused->code);
        $this->assertSame($files, DB::table('stored_files')->where('purpose', HardwareReleases::PURPOSE)->count(), 'Nothing of the refused upload is kept.');
        $this->assertSame(1, DB::table('hardware_releases')->where('hardware_type', 'reader')->where('comparable_version', '0.4')->count());
    }

    public function test_a_program_is_an_elf_file_and_a_type_that_takes_no_releases_takes_none(): void
    {
        $releases = $this->app->make(HardwareReleases::class);

        $notElf = $releases->add(HardwareType::Reader, '0.4.0', $this->program("#!/bin/sh\necho reader\n"), ActedBy::person($this->person));
        $noReleases = $releases->add(HardwareType::WallDisplay, '0.4.0', $this->program(ReleaseFixture::program()), ActedBy::person($this->person));

        $this->assertInstanceOf(FileRefused::class, $notElf);
        $this->assertSame(FileRefusalReason::TypeNotTaken, $notElf->reason);
        $this->assertInstanceOf(Refusal::class, $noReleases);
        $this->assertSame(RefusalCode::NotFound, $noReleases->code);
        $this->assertSame(0, DB::table('hardware_releases')->where('comparable_version', '0.4')->count());
    }

    public function test_a_release_is_never_changed_and_removing_it_ends_every_order_that_names_it(): void
    {
        $forward = $this->release('0.4.0');
        $piece = $this->ordered($forward, null);
        $program = $this->app->make(HardwareReleases::class)->programOf($forward);
        $this->assertNotNull($program);
        $this->assertSame([strlen(ReleaseFixture::program()), hash('sha256', ReleaseFixture::program())], [$program->size_bytes, $program->sha256]);

        foreach (['version' => '0.4.1', 'hardware_type' => 'wallDisplay', 'comparable_version' => '0.4.1'] as $column => $value) {
            try {
                $forward->setAttribute($column, $value);
                $forward->save();
                $this->fail("A release's {$column} was changed.");
            } catch (AuditPathViolation) {
                $forward->refresh();
            }
        }
        $piece->fill(['release_ordered_by_person_id' => null, 'release_ordered_by_integration_key_id' => $this->keyOfPerson(), 'release_fault' => 'The program did not reach the server in its time.']);
        DB::transaction(static fn (): bool => $piece->save());
        $updates = DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $piece->public_id)->where('action', 'updated')->count();
        $this->app->make(HardwareReleases::class)->remove($forward);

        $piece->refresh();
        $this->assertSame([null, null, null, null, null, null], [$piece->release_id, $piece->release_ordered_at, $piece->release_ordered_by_person_id, $piece->release_ordered_by_integration_key_id, $piece->release_back_from, $piece->release_fault]);
        $this->assertSame($updates + 1, DB::table('audit_entries')->where('record_type', 'hardware')->where('record_public_id', $piece->public_id)->where('action', 'updated')->count(), 'Ending the order is written through the audit path.');
        $this->assertFalse(DB::table('hardware_releases')->where('id', $forward->id)->exists());
        $this->assertFalse(DB::table('stored_files')->where('id', $program->id)->exists());
    }

    /**
     * Make the reader's key from a seed of the test's choosing, through the command.
     *
     * @param  string  $seed  The 32-byte seed.
     * @return array{0: int, 1: string} The command's exit code and what it printed.
     */
    private function makeKey(string $seed): array
    {
        $random = new FixedRandomSource;
        $random->queue($seed);
        $this->app->instance(HardwareReleaseKeys::class, new HardwareReleaseKeys($this->app->make(WorkingStore::class), $this->app->make(Keyring::class), $random, $this->log));
        $made = $this->runCommand('mh:hardware:make-release-key', ['--type' => 'reader']);
        $this->app->forgetInstance(HardwareReleaseKeys::class);

        return $made;
    }

    /**
     * The row key of an integration key made by the test's person.
     */
    private function keyOfPerson(): int
    {
        return DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Key '.$this->ids->next()->value, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace], null, null, $this->person->publicId()))->key->id;
    }

    /**
     * Remove the reader's key, so the test starts and ends with none.
     */
    private function forgetKey(): void
    {
        $this->app->make(WorkingStore::class)->write(WorkingTable::HardwareReleaseKeys, static fn (Builder $table): int => $table->where('hardware_type', 'reader')->delete());
    }

    /**
     * A reader's release of the fixture's program, made by the test's person.
     *
     * @param  string  $version  Its version.
     */
    private function release(string $version): HardwareRelease
    {
        $kept = $this->app->make(HardwareReleases::class)->add(HardwareType::Reader, $version, $this->program(ReleaseFixture::program()), ActedBy::person($this->person));
        $this->assertIsArray($kept);
        $this->made[] = $kept[0];

        return $kept[0];
    }

    /**
     * A reader of its own, ordered to run a release.
     *
     * @param  HardwareRelease  $release  The release.
     * @param  ?string  $backFrom  The version the order goes back from; null for none.
     */
    private function ordered(HardwareRelease $release, ?string $backFrom): Hardware
    {
        $piece = $this->piece();
        $piece->fill([
            'release_id' => $release->id,
            'release_ordered_at' => CarbonImmutable::now(),
            'release_ordered_by_person_id' => $this->person->id,
            'release_back_from' => $backFrom,
        ]);
        DB::transaction(static fn (): bool => $piece->save());

        return $piece;
    }

    /**
     * A piece of its own, a reader unless told, never ordered.
     *
     * @param  HardwareType  $type  Its type.
     */
    private function piece(HardwareType $type = HardwareType::Reader): Hardware
    {
        $piece = $this->app->make(HardwareService::class)->add('Piece '.$this->ids->next()->value, $type, ActedBy::person($this->person));
        $this->assertInstanceOf(Hardware::class, $piece);

        return $piece;
    }

    /**
     * A program as an upload is read: a file of the given bytes, from its start.
     *
     * @param  string  $bytes  Its bytes.
     */
    private function program(string $bytes): \SplFileObject
    {
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();

        return $file;
    }
}
