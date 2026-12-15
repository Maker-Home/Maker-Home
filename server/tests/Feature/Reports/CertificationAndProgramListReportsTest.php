<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Requests\Certifications\ListCertificationsRequest;
use App\Http\Requests\Programs\ListProgramsRequest;
use App\Http\Requests\SessionRequests\RequestSessionRequest;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationPermission;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\MembershipDays;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Reports\ReportDefinitions;
use App\Support\Certifications\CertificationDetails;
use App\Support\Demand\DemandSettings;
use App\Support\Memberships\Money;
use App\Support\Permissions\GrantLimit;
use App\Support\Programs\NewProgram;
use App\Support\Reports\ReportQuery;
use App\Support\Sessions\PricingLevelInput;
use App\Support\System\SystemSettings;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The lists of certifications and of programs as reports (docs/design.md REP-3, ADM-1, PRM-5): each gives
 * the rows its list gives under each of the list's filters, by the same names; a deleted certification is
 * in and a retired program is out, as in the lists; a filter the list refuses finds none; a filter that
 * asks a permission is refused to a reader without it, and the demand's columns are empty for a reader who
 * does not see every program's demand; a steward who reaches some certifications alone, and a member who
 * reaches some programs alone, may not run them; and a run costs the same statements for one row as for
 * fifty-one.
 *
 * Every record is named with a word of the test's own and the lists and the reports searched for it,
 * since other tests of the run leave certifications and programs of their own.
 */
final class CertificationAndProgramListReportsTest extends ReportsTestCase
{
    /** The form requests the operations called here bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ListCertificationsRequest::class, ListProgramsRequest::class, CreateCertificationRequest::class, CreateAreaRequest::class, RequestSessionRequest::class];

    /** How many rows the test of a run's cost adds. */
    private const int MORE_ROWS = 50;

    public function test_the_certifications_report_gives_the_rows_the_list_gives_under_each_filter(): void
    {
        [, $keeper] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit]);
        $word = $this->word();
        $area = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Bench room '.$word], $keeper)->assertStatus(201)->json('id');
        $required = $this->certification($keeper, ['name' => "Alpha {$word}", 'areaId' => $area, 'validityDays' => 365]);
        $carrying = $this->certification($keeper, ['name' => "Bravo {$word}"]);
        $checked = $this->certification($keeper, ['name' => "Charlie {$word}", 'requirements' => [['type' => 'identityCheck'], ['type' => 'credential', 'accepts' => 'either']]]);
        $deleted = $this->certification($keeper, ['name' => "Delta {$word}"]);
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$area.'/requirements', ['certifications' => [['certificationId' => $required, 'required' => true]]], $keeper)->assertStatus(200);
        DB::transaction(function () use ($carrying): void {
            $record = $this->stored(Certification::class)->where('public_id', $carrying)->firstOrFail();
            (new CertificationPermission(['certification_id' => $record->id, 'permission' => Permission::EventsSessionView->value]))->save();
        });
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$deleted, null, $keeper)->assertStatus(200);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationView]);

        foreach ([[], ['requiredToEnter' => 'true'], ['requiredToEnter' => 'false'], ['carriesPermissions' => 'true'], ['carriesPermissions' => 'false'], ['retired' => 'true']] as $filter) {
            $filters = ['search' => $word, ...$filter];
            $listed = (array) $this->callOperation('GET', '/api/v1/certifications?'.http_build_query([...$filters, 'limit' => 200]), null, $admin)->assertStatus(200)->json('items');
            $rows = $this->rows($this->runReport('certificationList', $filters, $admin));
            $this->assertSame(array_column($listed, 'name'), array_column($rows, 'name'), 'The report keeps to the list under '.json_encode($filters));
            $this->assertSame(array_map(static fn (array $listedRow): int => count($listedRow['requirements']), $listed), array_map(static fn (array $row): int => $row['requirements'] === '' ? 0 : count(explode('; ', $row['requirements'])), $rows));
        }

        $rows = $this->rows($this->runReport('certificationList', ['search' => $word], $admin));
        $this->assertSame(["Bravo {$word}", "Charlie {$word}", "Alpha {$word}"], array_column($rows, 'name'), 'The whole organization\'s first, then by area, by name within each, a deleted one left out.');
        $this->assertSame(['Bench room '.$word, 365, true, false, ''], [$rows[2]['managedFrom'], $rows[2]['validityDays'], $rows[2]['requiredToEnter'], $rows[2]['carriesPermissions'], $rows[2]['requirements']]);
        $this->assertSame([null, null, false, true, ''], [$rows[0]['managedFrom'], $rows[0]['validityDays'], $rows[0]['requiredToEnter'], $rows[0]['carriesPermissions'], $rows[0]['requirements']]);
        $this->assertSame('an ID check; an access card or a scanned QR badge', $rows[1]['requirements'], 'Its own requirements in their order, in words.');
        $this->assertSame([null, null, null], [$rows[0]['retiredAt'], $rows[1]['retiredAt'], $rows[2]['retiredAt']]);
        $gone = $this->rows($this->runReport('certificationList', ['search' => $word, 'retired' => 'true'], $admin));
        $this->assertSame(["Delta {$word}"], array_column($gone, 'name'), 'The deleted ones alone where asked.');
        $this->assertNotNull($gone[0]['retiredAt'], 'A deleted certification says when.');
    }

    public function test_the_programs_report_gives_the_rows_the_list_gives_under_each_filter(): void
    {
        $this->settings->set(DemandSettings::THRESHOLD, 1);
        $word = $this->word();
        $wanted = $this->program("Alpha {$word}", 2500, 120 * 60);
        $quiet = $this->program("Bravo {$word}", 0, 90 * 60 + 30);
        $retired = $this->program("Charlie {$word}", 0, 60 * 60);
        $this->app->make(Programs::class)->retire($retired);
        [$asker, $askerHeaders] = $this->signedIn();
        $this->callOperation('POST', '/api/v1/people/'.$asker->public_id.'/sessionRequests', ['programId' => $wanted->public_id], [...$askerHeaders, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $teacher = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $quiet, $teacher));
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsProgramView, Permission::EventsDemandView, Permission::EventsProgramInstructorView]);

        $filters = [[], ['scheduled' => 'true'], ['scheduled' => 'false'], ['needsTeacher' => 'true'], ['needsTeacher' => 'false'], ['unmetDemand' => 'true'], ['unmetDemand' => 'false'], ['needsMoreInstructors' => 'true'], ['needsMoreInstructors' => 'false'], ['instructorId' => $teacher->public_id]];
        foreach ($filters as $filter) {
            $query = ['search' => $word, ...$filter];
            $listed = (array) $this->callOperation('GET', '/api/v1/programs?'.http_build_query([...$query, 'limit' => 200]), null, $admin)->assertStatus(200)->json('items');
            $rows = $this->rows($this->runReport('programList', $query, $admin));
            $this->assertSame(array_column($listed, 'name'), array_column($rows, 'name'), 'The report keeps to the list under '.json_encode($query));
            $this->assertSame(array_column(array_column($listed, 'demand'), 'needsTeacher'), array_column($rows, 'needsTeacher'));
            $this->assertSame(array_column($listed, 'seats'), array_column($rows, 'seats'));
        }

        $rows = $this->rows($this->runReport('programList', ['search' => $word], $admin));
        $this->assertSame(["Alpha {$word}", "Bravo {$word}"], array_column($rows, 'name'), 'By name, a retired one left out.');
        $this->assertSame([2500, 120, true, false], [$rows[0]['memberPrice'], $rows[0]['durationMinutes'], $rows[0]['needsTeacher'], $rows[0]['unmetDemand']]);
        $this->assertSame([0, 91, false, null], [$rows[1]['memberPrice'], $rows[1]['durationMinutes'], $rows[1]['needsTeacher'], $rows[1]['nextSessionAt']]);
        $this->assertSame(["Bravo {$word}"], array_column($this->rows($this->runReport('programList', ['search' => $word, 'instructorId' => $teacher->public_id], $admin)), 'name'));
    }

    public function test_a_filter_the_list_would_refuse_finds_nothing(): void
    {
        [, $keeper] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate]);
        $this->certification($keeper, ['name' => 'Ab '.$this->word()]);
        $this->program('Ab '.$this->word(), 0, 3600);
        [, $admin] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationView, Permission::EventsProgramView, Permission::EventsProgramInstructorView]);

        $this->callOperation('GET', '/api/v1/certifications?search=a', null, $admin)->assertStatus(400);
        $this->assertSame([], $this->rows($this->runReport('certificationList', ['search' => 'a'], $admin)));
        $this->callOperation('GET', '/api/v1/programs?instructorId=not-an-id', null, $admin)->assertStatus(400);
        $this->assertSame([], $this->rows($this->runReport('programList', ['instructorId' => 'not-an-id'], $admin)));
        $this->assertSame([], $this->rows($this->runReport('programList', ['instructorId' => $this->unknownId()->value], $admin)), 'A person not on file keeps every program out, as the list does.');
    }

    public function test_a_filter_that_asks_a_permission_is_refused_without_it_and_the_demand_is_empty_for_such_a_reader(): void
    {
        $this->settings->set(DemandSettings::THRESHOLD, 0);
        $word = $this->word();
        $this->program("Alpha {$word}", 0, 3600);
        // A role that views programs views their demand too; a key holds the permissions it is given alone.
        $headers = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsProgramView]);
        $teacher = $this->people->withSignIn();

        foreach (['needsTeacher' => 'true', 'unmetDemand' => 'false'] as $name => $value) {
            $this->callOperation('POST', '/api/v1/reports/programList/runs', ['parameters' => [$name => $value]], $headers)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'events.demand.view');
        }
        $this->callOperation('POST', '/api/v1/reports/programList/runs', ['parameters' => ['instructorId' => $teacher->public_id]], $headers)
            ->assertStatus(403)->assertJsonPath('error.permission', 'events.programInstructor.view');
        $rows = $this->rows($this->runReport('programList', ['search' => $word], $headers));
        $this->assertSame([["Alpha {$word}", null, null]], array_map(static fn (array $row): array => [$row['name'], $row['needsTeacher'], $row['unmetDemand']], $rows), 'The demand is given to a reader of every program\'s demand alone.');
    }

    public function test_a_steward_of_one_area_and_a_member_may_not_run_them(): void
    {
        [, $keeper] = $this->signedIn([Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit]);
        $area = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Bench room '.$this->word()], $keeper)->assertStatus(201)->json('id');
        $steward = $this->steward($area);
        $holder = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();
        [, $member] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView], person: $holder);

        $this->callOperation('GET', '/api/v1/certifications', null, $steward)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/reports/certificationList/runs', [], $steward)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certification.view');
        $this->callOperation('GET', '/api/v1/programs', null, $member)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/reports/programList/runs', [], $member)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'events.program.view');
    }

    public function test_a_run_costs_the_same_statements_for_one_row_as_for_fifty_one(): void
    {
        $definitions = $this->app->make(ReportDefinitions::class);
        $days = $this->app->make(MembershipDays::class);
        $certifications = $this->app->make(Certifications::class);
        foreach (['certificationList', 'programList'] as $key) {
            $definition = $definitions->find($key);
            $this->assertNotNull($definition);
            $word = $this->word();
            $make = $key === 'certificationList'
                ? fn (): mixed => DB::transaction(fn (): Certification => $certifications->create(new CertificationDetails("Row {$word} ".$this->ids->next()->value, '', null, 30, 0, 0, [RenewalMethod::Grant], null, null)))
                : fn (): mixed => $this->program("Row {$word} ".$this->ids->next()->value, 0, 3600);
            $this->actors->actingAs(FakeActorContext::person(), $make);
            $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now(), ['search' => $word]);
            // A first run reads once whether the offers to teach are kept yet, which a process remembers.
            $definition->rows($query(), 10_000);
            $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
            $this->actors->actingAs(FakeActorContext::person(), static function () use ($make): void {
                foreach (range(1, self::MORE_ROWS) as $ignored) {
                    $make();
                }
            });
            $rows = [];
            $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
                return $rows = $definition->rows($query(), 10_000);
            });

            $this->assertCount(self::MORE_ROWS + 1, $rows, $key);
            $this->assertSame($before, $after, "Fifty more rows take no read of their own: {$key}.");
            $this->assertCount(4, $definition->rows($query(), 3), 'A run gives its limit and one row past it.');
        }
    }

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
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
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A word of the test's own, for the names it makes and the searches it runs.
     */
    private function word(): string
    {
        return 'w'.strtolower($this->ids->next()->value);
    }

    /**
     * Define a certification through the operation.
     *
     * @param  array<string, string>  $as  The keeper's headers.
     * @param  array<string, mixed>  $fields  Its fields, its name among them.
     * @return string Its id.
     */
    private function certification(array $as, array $fields): string
    {
        return (string) $this->callOperation('POST', '/api/v1/certifications', $fields, [...$as, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
    }

    /**
     * A program for everyone, of a name, a member's price and a length.
     *
     * @param  string  $name  Its name.
     * @param  int  $memberPrice  The member's price, in minor units.
     * @param  int  $lengthSeconds  How long a session of it runs.
     */
    private function program(string $name, int $memberPrice, int $lengthSeconds): Program
    {
        return $this->app->make(ProgramFixture::class)->program(new NewProgram(
            $name,
            'A program of the test\'s own.',
            [new PricingLevelInput(null, null, null, new Money($memberPrice, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)), null, null, null)],
            $lengthSeconds,
            4,
            [['fromAge' => 0, 'line' => AgeLine::Alone]],
            ProgramType::ClassProgram,
            ProgramAudience::Everyone));
    }

    /**
     * A person signed in who views certifications within one area alone, and runs reports everywhere.
     *
     * @param  string  $areaId  The area.
     * @return array<string, string>
     */
    private function steward(string $areaId): array
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $this->grantPermissions($person, self::viewing([Area::Certifications]), new GrantLimit(HoldingLimitType::Area, $areaId));

        return $headers;
    }

    /**
     * Run a report for today with some of its filters, answered as declared.
     *
     * @param  string  $key  The report's key.
     * @param  array<string, string>  $filters  The list's filters, by name.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(string $key, array $filters, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $filters === [] ? [] : ['parameters' => $filters], $headers)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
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

    /**
     * The permissions to view every record of the areas named, what a holder who only looks there holds.
     *
     * @param  list<Area>  $areas  The areas.
     * @return list<Permission> Their view permissions.
     */
    private static function viewing(array $areas): array
    {
        return array_values(array_filter(self::everyPermissionOf($areas), static fn (Permission $permission): bool => $permission->action() === 'view'));
    }
}
