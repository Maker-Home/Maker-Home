<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Services\Backups\BackupMaker;
use App\Services\Backups\RestoreTester;
use App\Support\Api\OperationDeclarations;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\PostgresTools;
use Illuminate\Routing\Route;

/**
 * The operation readBackupStatus (docs/design.md OPS-36): the last good backup, when, its size and where
 * it went; the last tested restore, when and how it ended; and whether the backup is stale. It declares
 * what the designed contract gives it, refuses an input field it does not declare, refuses what its
 * declarations refuse, and its answer is never stored along the way. It takes no id, so no other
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
        ], $answer->json());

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

    public function test_the_route_declares_what_the_designed_contract_gives(): void
    {
        /** @var array{paths: array<string, array<string, mixed>>} $contract */
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        /** @var array{operationId: string, tags: list<string>, x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>} $designed */
        $designed = $contract['paths']['/api/v1/backups/status']['get'];
        $operations = $this->app->make(OperationDeclarations::class);
        $route = null;
        foreach ($this->app['router']->getRoutes()->getRoutes() as $candidate) {
            if ($operations->isOperation($candidate) && $operations->operationId($candidate) === 'readBackupStatus') {
                $route = $candidate;
            }
        }
        $this->assertInstanceOf(Route::class, $route);
        $declared = $operations->read($route);

        $this->assertSame(['readBackupStatus', ['system']], [$designed['operationId'], $designed['tags']]);
        $this->assertSame(['GET', 'api/v1/backups/status'], [$declared->method, $declared->path]);
        $this->assertSame($designed['x-permission'], $declared->permission?->value);
        $this->assertSame($designed['x-rateLimitClass'], $declared->rateLimitClass->value);
        $this->assertSame($designed['x-freshProof'], $declared->freshProof->value);
        $this->assertSame($designed['x-scopes'], array_map(static fn (TokenScope $scope): string => $scope->value, $declared->scopes));
        $this->assertFalse($declared->takesIdempotencyKey);
        $this->assertSame([], $declared->refusals);
    }
}
