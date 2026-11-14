<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\BackupKind;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\RestoreTester;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\PostgresTools;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The operation readBackupStatus (docs/design.md OPS-36): the last good backup, when, its size and where
 * it went; the last tested restore, when and how it ended; and whether the backup is stale. It refuses
 * an input field it does not declare and what its declarations refuse, and its answer is never stored
 * along the way. It takes no id, so no other
 * person's record can be named to it.
 */
final class ReadBackupStatusTest extends BackupsTestCase
{
    public function test_it_answers_the_last_good_backup_the_last_restore_test_and_staleness_and_is_not_stored(): void
    {
        [, $as] = $this->person([Permission::SystemBackupView]);
        $this->travelPastEveryRun();
        $good = $this->app->make(BackupMaker::class)->run();
        $this->travel(5)->minutes();
        $this->app->instance(PostgresTools::class, new PostgresTools([]));
        $this->app->forgetInstance(BackupMaker::class);
        $this->app->forgetInstance(RestoreTester::class);
        $this->app->make(BackupMaker::class)->run();
        $test = $this->app->make(RestoreTester::class)->test();

        $answer = $this->callOperation('GET', '/api/v1/backups/status', headers: $as);
        $files = DB::table('backup_runs')->where('batch', $good->batch)->where('contents', BackupKind::StoredFiles->value)->first(['name', 'size_bytes', 'finished_at']);
        $this->assertNotNull($files);

        $answer->assertStatus(200);
        $this->assertSame('no-store', $answer->headers->get('Cache-Control'));
        $this->assertSame([
            'lastGoodBackup' => [
                'finishedAt' => $good->finishedAt->format('Y-m-d\TH:i:s\Z'),
                'sizeBytes' => $good->sizeBytes,
                'destination' => $this->destination,
                'location' => $this->folder.'/'.$good->name,
            ],
            'lastRestoreTest' => [
                'finishedAt' => $test->finishedAt->format('Y-m-d\TH:i:s\Z'),
                'outcome' => 'failed',
            ],
            'stale' => false,
            'lastWholeStoredFiles' => [
                'finishedAt' => CarbonImmutable::parse((string) $files->finished_at)->utc()->format('Y-m-d\TH:i:s\Z'),
                'sizeBytes' => (int) $files->size_bytes,
                'destination' => $this->destination,
                'location' => $this->folder.'/'.$files->name,
            ],
        ], $answer->json(), 'The backup of the stored files the good run made is the last whole one.');

        $this->settings->set(BackupSettings::STALE_AFTER_HOURS, 2);
        $this->travel(3)->hours();
        $this->assertTrue($this->callOperation('GET', '/api/v1/backups/status', headers: $as)->json('stale'));
    }

    public function test_an_undeclared_input_field_is_refused(): void
    {
        [, $as] = $this->person([Permission::SystemBackupView]);

        $this->callOperation('GET', '/api/v1/backups/status?destination=elsewhere', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['destination']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $as] = $this->person();
        [, $personal] = $this->person([Permission::SystemBackupView], TokenScope::PersonalToken);

        $this->callOperation('GET', '/api/v1/backups/status')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/backups/status', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/backups/status', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
