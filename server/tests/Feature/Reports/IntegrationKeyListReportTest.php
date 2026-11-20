<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\IntegrationKeys\ListIntegrationKeysRequest;
use App\Http\Requests\IntegrationKeys\MakeIntegrationKeyRequest;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The list of integration keys as a report (docs/design.md REP-3, ADM-1, INT-14, PRM-8): it gives the
 * keys the list gives under the same filters, by the same names, in the list's order, each quiet, revoked
 * or outliving its maker as the list works it out; a run for a past day holds the keys made by its end;
 * and a run costs the same statements for one key as for fifty-one. Keys are the system's permissions, so
 * the report is refused to a caller without the permission that views them, a key that holds it is
 * answered, and an export's file holds no part of any key's text.
 *
 * Keys are made with names of the test's own and looked for by those names, since other tests of the run
 * leave keys of their own.
 */
final class IntegrationKeyListReportTest extends ReportsTestCase
{
    /** The form requests of the list and of making a key, forgotten after each call. */
    private const array KEY_REQUESTS = [ListIntegrationKeysRequest::class, MakeIntegrationKeyRequest::class];

    /** How many keys the test of a run's cost adds. */
    private const int MORE_KEYS = 50;

    public function test_the_report_gives_the_keys_the_list_gives_under_the_same_filters(): void
    {
        [$maker, $makerHeaders] = $this->maker();
        $plain = $this->makeKey($makerHeaders, [Permission::AccessToolView]);
        $personal = $this->makeKey($makerHeaders, [Permission::MembersPersonView]);
        $quiet = $this->makeKey($makerHeaders, [Permission::AccessToolView], 60);
        $revoked = $this->makeKey($makerHeaders, [Permission::AccessToolView]);
        $this->callOperation('DELETE', '/api/v1/integrationKeys/'.$revoked['id'], null, $this->withTagOf('/api/v1/integrationKeys/'.$revoked['id'], $makerHeaders))->assertSuccessful();
        [$leaving, $leavingHeaders] = $this->maker();
        $outliving = $this->makeKey($leavingHeaders, [Permission::AccessToolView]);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Suspensions::class)->suspend($leaving, 'A test of a key outliving its maker', ActedBy::person($maker)));
        $this->travel(2)->minutes();
        $mine = [$plain['name'], $personal['name'], $quiet['name'], $revoked['name'], $outliving['name']];
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::SystemIntegrationKeyView]);

        foreach ([[], ['quiet' => 'true'], ['quiet' => 'false'], ['revoked' => 'true'], ['revoked' => 'false'], ['readsPersonalData' => 'true'], ['readsPersonalData' => 'false'], ['outlivesMaker' => 'true'], ['outlivesMaker' => 'false']] as $filters) {
            $listed = $this->onlyMine((array) $this->callOperation('GET', '/api/v1/integrationKeys?'.http_build_query([...$filters, 'limit' => 200]), null, $admin)->assertStatus(200)->json('items'), $mine);
            $rows = $this->onlyMine($this->rows($this->runReport($filters, $admin)), $mine);
            $this->assertNotSame([], $rows, 'Some key of the test is kept under '.json_encode($filters));
            foreach (['name', 'type', 'state', 'quiet', 'readsPersonalData', 'outlivesMaker'] as $field) {
                $this->assertSame(array_column($listed, $field), array_column($rows, $field), "The report's {$field} keeps to the list under ".json_encode($filters));
            }
        }

        $rows = array_column($this->onlyMine($this->rows($this->runReport([], $admin)), $mine), null, 'name');
        $this->assertSame([$outliving['name'], $revoked['name'], $quiet['name'], $personal['name'], $plain['name']], array_keys($rows), 'The newest first.');
        $this->assertSame(['general', 'working', false, false, false], [$rows[$plain['name']]['type'], $rows[$plain['name']]['state'], $rows[$plain['name']]['quiet'], $rows[$plain['name']]['readsPersonalData'], $rows[$plain['name']]['outlivesMaker']]);
        $this->assertNotNull($rows[$plain['name']]['createdAt']);
        $this->assertNull($rows[$plain['name']]['lastUsedAt'], 'A key that never called was never used.');
        $this->assertTrue($rows[$personal['name']]['readsPersonalData']);
        $this->assertNotNull($rows[$personal['name']]['expiresAt']);
        $this->assertTrue($rows[$quiet['name']]['quiet']);
        $this->assertSame(['revoked', false], [$rows[$revoked['name']]['state'], $rows[$revoked['name']]['outlivesMaker']], 'A revoked key has outlived nobody.');
        $this->assertTrue($rows[$outliving['name']]['outlivesMaker']);
    }

    public function test_a_run_for_a_past_day_holds_the_keys_made_by_its_end(): void
    {
        [, $makerHeaders] = $this->maker();
        $early = $this->makeKey($makerHeaders, [Permission::AccessToolView]);
        $this->travel(2)->days();
        [, $lateHeaders] = $this->maker();
        $late = $this->makeKey($lateHeaders, [Permission::AccessToolView]);
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::SystemIntegrationKeyView]);
        $yesterday = now()->subDay()->format('Y-m-d');

        $past = $this->callOperation('POST', '/api/v1/reports/integrationKeyList/runs', ['on' => $yesterday], $admin)->assertStatus(202);
        $this->assertSame([$early['name']], array_column($this->onlyMine($this->rows($past), [$early['name'], $late['name']]), 'name'));
        $this->assertCount(2, $this->onlyMine($this->rows($this->runReport([], $admin)), [$early['name'], $late['name']]), 'Today holds both.');
    }

    public function test_a_run_costs_the_same_statements_for_one_key_as_for_fifty_one(): void
    {
        $keys = $this->app->make(IntegrationKeyService::class);
        $definition = $this->app->make(ReportDefinitions::class)->find('integrationKeyList');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $madeBy = $this->ids->next();
        $this->madeDirectly($keys, $madeBy);
        $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now());
        $rows = [];
        $before = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });
        $count = count($rows);
        foreach (range(1, self::MORE_KEYS) as $ignored) {
            $this->madeDirectly($keys, $madeBy);
        }
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });

        $this->assertCount($count + self::MORE_KEYS, $rows);
        $this->assertSame($before, $after, 'Fifty more keys take no read of their own.');
        $this->assertCount(4, $definition->rows($query(), 3), 'A run gives its limit and one row past it.');
    }

    public function test_a_caller_without_the_permission_is_refused_and_a_key_that_holds_it_is_answered(): void
    {
        [, $makerHeaders] = $this->maker();
        $made = $this->makeKey($makerHeaders, [Permission::AccessToolView]);
        [, $reportsAlone] = $this->signedIn([Permission::ReportsReportRun]);

        $this->callOperation('GET', '/api/v1/integrationKeys', null, $reportsAlone)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/reports/integrationKeyList/runs', [], $reportsAlone)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.integrationKey.view');
        $key = $this->key([Permission::ReportsReportRun, Permission::SystemIntegrationKeyView]);
        $this->assertSame([$made['name']], array_column($this->onlyMine($this->rows($this->runReport([], $key)), [$made['name']]), 'name'));
    }

    public function test_an_exports_file_holds_no_part_of_any_keys_text(): void
    {
        $this->storage();
        [, $makerHeaders] = $this->maker();
        $made = $this->makeKey($makerHeaders, [Permission::AccessToolView]);
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::SystemIntegrationKeyView]);
        $runId = (string) $this->runReport([], $admin)->json('id');

        $csv = (string) $this->callOperation('POST', '/api/v1/reportRuns/'.$runId.'/exports', null, $admin)->assertStatus(200)->streamedContent();

        $this->assertStringContainsString($made['name'], $csv);
        $this->assertStringNotContainsString($made['text'], $csv);
        $this->assertStringNotContainsString($made['publicId'], $csv, 'Not even the public part of the key.');
        $this->assertStringNotContainsString(substr($made['text'], -16), $csv, 'Nor its secret.');
    }

    /**
     * Call an operation, as the base class does, forgetting the list's and making's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::KEY_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in who makes and revokes keys and holds what the test's keys are given.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function maker(): array
    {
        return $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::ReportsPersonalDataExport, Permission::AccessToolView, Permission::MembersPersonView]);
    }

    /**
     * Make a key through the operation, with an end thirty days on.
     *
     * @param  array<string, string>  $as  The maker's headers.
     * @param  list<Permission>  $permissions  What it is given.
     * @param  ?int  $heartbeatIntervalSeconds  How often it is expected to call; null for no expectation.
     * @return array{id: string, name: string, publicId: string, text: string}
     */
    private function makeKey(array $as, array $permissions, ?int $heartbeatIntervalSeconds = null): array
    {
        $name = 'Key '.$this->ids->next()->value;
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => $name,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'heartbeatIntervalSeconds' => $heartbeatIntervalSeconds,
        ], $as)->assertStatus(201);

        return ['id' => (string) $made->json('integrationKey.id'), 'name' => $name, 'publicId' => (string) $made->json('integrationKey.publicId'), 'text' => (string) $made->json('key')];
    }

    /**
     * Make a key through the service, as one maker.
     *
     * @param  IntegrationKeyService  $keys  The service.
     * @param  PublicId  $madeBy  The maker.
     */
    private function madeDirectly(IntegrationKeyService $keys, PublicId $madeBy): void
    {
        DB::transaction(fn (): MadeKey => $keys->make('Key '.$this->ids->next()->value, [Permission::AccessToolView], null, null, $madeBy));
    }

    /**
     * The entries, rows or items, whose name is one of the test's own, in their order.
     *
     * @param  array<mixed>  $entries  The entries, each by field.
     * @param  list<string>  $names  The test's names.
     * @return list<array<string, mixed>>
     */
    private function onlyMine(array $entries, array $names): array
    {
        $mine = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && in_array($entry['name'] ?? null, $names, true)) {
                /** @var array<string, mixed> $entry */
                $mine[] = $entry;
            }
        }

        return $mine;
    }

    /**
     * Run the report for today with some of its filters, answered as declared.
     *
     * @param  array<string, string>  $filters  The list's filters, by name.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $filters, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/integrationKeyList/runs', $filters === [] ? [] : ['parameters' => $filters], $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function rows(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), array_values((array) $response->json('result.rows')));
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function queriesOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
