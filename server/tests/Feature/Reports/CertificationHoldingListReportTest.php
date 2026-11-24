<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Areas\CreateAreaRequest;
use App\Http\Requests\Certifications\CreateCertificationRequest;
use App\Http\Requests\Certifications\GrantCertificationRequest;
use App\Http\Requests\Certifications\ListCertificationHoldingsRequest;
use App\Http\Requests\Certifications\RevokeCertificationHoldingRequest;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Database\Fixtures\CourseFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The list of certification holdings as a report (docs/design.md REP-3, ADM-1, CERT-6, CERT-13): it gives
 * the holdings the list gives under the same filters, by the same names, in the list's order, each
 * standing as the list says it; a run for a past day holds the holdings on file by its end, each standing
 * on that day; a filter the list refuses finds none; and a run costs the same statements for one holding
 * as for fifty-one. The filter of what a certification carries gives what the list gives, and only to a
 * caller who sees the roles of every person, as the list takes it. Certifications decide access, so the report is refused to a caller without the
 * permission that views holdings, and to an area's steward or a course's instructor who holds it for
 * those alone, whether run, saved as a view or scheduled; and a caller who may not see a holder's name is
 * given no row of them, as the list gives them none.
 *
 * Holdings are made of certifications of the test's own and looked for by those certifications, since
 * other tests of the run leave holdings of their own.
 */
final class CertificationHoldingListReportTest extends ReportsTestCase
{
    /** The form requests of the list and of making certifications, forgotten after each call. */
    private const array CERTIFICATION_REQUESTS = [ListCertificationHoldingsRequest::class, CreateCertificationRequest::class, GrantCertificationRequest::class, RevokeCertificationHoldingRequest::class, CreateAreaRequest::class];

    /** How many holdings the test of a run's cost adds. */
    private const int MORE_HOLDINGS = 50;

    /** The figures of a certification that runs out: valid for 30 days, renewable 10 days before and after. */
    private const array EXPIRING = ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 10, 'renewalMethods' => ['grant']];

    public function test_the_report_gives_the_holdings_the_list_gives_under_the_same_filters(): void
    {
        $keeper = $this->keeper();
        $expiring = $this->certification($keeper, self::EXPIRING);
        $forever = $this->certification($keeper);
        $expired = $this->people->person(name: 'Avery Example');
        $this->grant($keeper, $expired, $expiring);
        $this->travel(35)->days();
        $keeper = $this->keeper();
        $current = $this->people->person(name: 'Blake Example');
        $this->grant($keeper, $current, $expiring);
        $this->grant($keeper, $current, $forever);
        $revoked = (string) $this->grant($keeper, $this->people->person(name: 'Casey Example'), $expiring)->json('id');
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$revoked.'/revoke', ['reason' => 'Left the shop rules.'], $keeper)->assertStatus(200);
        $admin = $this->viewer();

        foreach ([['certificationId' => $expiring], ['certificationId' => $expiring, 'state' => 'expired'], ['certificationId' => $expiring, 'state' => 'revoked'], ['certificationId' => $expiring, 'state' => 'current'], ['certificationId' => $forever]] as $filters) {
            $listed = (array) $this->callOperation('GET', '/api/v1/certificationHoldings?'.http_build_query([...$filters, 'limit' => 200]), null, $admin)->assertStatus(200)->json('items');
            $rows = $this->rows($this->runReport($filters, $admin));
            $this->assertSame(array_column(array_column($listed, 'person'), 'name'), array_column($rows, 'person'), 'The report keeps to the list under '.json_encode($filters));
            $this->assertSame(array_column($listed, 'state'), array_column($rows, 'state'));
            $this->assertSame(array_column($listed, 'validFrom'), array_column($rows, 'validFrom'));
            $this->assertSame(array_column($listed, 'validUntil'), array_column($rows, 'validUntil'));
        }

        $rows = $this->rows($this->runReport(['certificationId' => $expiring], $admin));
        $this->assertSame(['Avery Example', 'Blake Example', 'Casey Example'], array_column($rows, 'person'), 'By the holder\'s name.');
        $this->assertSame(['expired', 'current', 'revoked'], array_column($rows, 'state'));
        $this->assertSame([$this->day(-35), $this->day(-6)], [$rows[0]['validFrom'], $rows[0]['validUntil']]);
        $this->assertNotNull($rows[1]['lastGrantedAt']);
        $certificationName = $this->stored(Certification::class)->where('public_id', $expiring)->value('name');
        $this->assertSame([$certificationName], array_values(array_unique(array_column($rows, 'certification'))));
        $this->assertSame([null], array_values(array_unique(array_column($this->rows($this->runReport(['certificationId' => $forever], $admin)), 'validUntil'))), 'One that never expires has no last day.');
    }

    public function test_a_run_for_a_past_day_holds_the_holdings_on_file_by_its_end_each_standing_on_that_day(): void
    {
        $keeper = $this->keeper();
        $expiring = $this->certification($keeper, self::EXPIRING);
        $this->grant($keeper, $this->people->person(name: 'Early Example'), $expiring);
        $this->travel(35)->days();
        $this->grant($this->keeper(), $this->people->person(name: 'Late Example'), $expiring);
        $admin = $this->viewer();

        $past = $this->callOperation('POST', '/api/v1/reports/certificationHoldingList/runs', ['on' => $this->day(-1), 'parameters' => ['certificationId' => $expiring]], $admin)->assertStatus(202);
        $this->assertSame(['Early Example'], array_column($this->rows($past), 'person'));
        $this->assertSame(['expired'], array_column($this->rows($past), 'state'));
        $daysAgo = $this->callOperation('POST', '/api/v1/reports/certificationHoldingList/runs', ['on' => $this->day(-12), 'parameters' => ['certificationId' => $expiring, 'state' => 'dueForRenewal']], $admin)->assertStatus(202);
        $this->assertSame(['Early Example'], array_column($this->rows($daysAgo), 'person'), 'A state is the one on the run\'s day.');
        $this->assertCount(2, $this->rows($this->runReport(['certificationId' => $expiring], $admin)), 'Today holds both.');
    }

    public function test_the_filter_of_what_a_certification_carries_gives_what_the_list_gives_and_only_to_a_caller_who_sees_every_persons_roles(): void
    {
        $keeper = $this->keeper();
        $certification = $this->certification($keeper);
        $this->grant($keeper, $this->people->person(name: 'Avery Example'), $certification);
        $this->grant($keeper, $this->people->person(name: 'Blake Example'), $certification);
        [, $roles] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemRoleView]);

        foreach (['true' => [], 'false' => ['Avery Example', 'Blake Example']] as $carrying => $expected) {
            $filters = ['certificationId' => $certification, 'carriesPermissions' => (string) $carrying];
            $listed = (array) $this->callOperation('GET', '/api/v1/certificationHoldings?'.http_build_query([...$filters, 'limit' => 200]), null, $roles)->assertStatus(200)->json('items');
            $rows = $this->rows($this->runReport($filters, $roles));
            $this->assertSame($expected, array_column(array_column($listed, 'person'), 'name'));
            $this->assertSame($expected, array_column($rows, 'person'), 'The report keeps to the list under carriesPermissions='.$carrying);
        }

        $this->callOperation('POST', '/api/v1/reports/certificationHoldingList/runs', ['parameters' => ['carriesPermissions' => 'false']], $this->viewer())->assertStatus(403);
    }

    public function test_a_filter_the_list_would_refuse_finds_nothing(): void
    {
        $keeper = $this->keeper();
        $this->grant($keeper, $this->people->person(), $this->certification($keeper));
        $admin = $this->viewer();

        $this->callOperation('GET', '/api/v1/certificationHoldings?state=forever', null, $admin)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/certificationHoldings?certificationId=not-an-id', null, $admin)->assertStatus(400);
        $this->assertSame([], $this->rows($this->runReport(['certificationId' => 'not-an-id'], $admin)));
        $this->assertSame([], $this->rows($this->runReport(['certificationId' => $this->unknownId()->value], $admin)), 'A certification not on file keeps every holding out, as the list does.');
    }

    public function test_a_run_costs_the_same_statements_for_one_holding_as_for_fifty_one(): void
    {
        $keeper = $this->keeper();
        $id = $this->certification($keeper, self::EXPIRING);
        $certification = $this->stored(Certification::class)->where('public_id', $id)->firstOrFail();
        $holdings = $this->app->make(CertificationHoldings::class);
        $definition = $this->app->make(ReportDefinitions::class)->find('certificationHoldingList');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $this->actors->actingAs(FakeActorContext::person(), fn (): bool|Refusal => $holdings->grantFromImport($this->people->person(), $certification, $days->today()));
        $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now(), ['certificationId' => $id]);
        $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
        $this->actors->actingAs(FakeActorContext::person(), function () use ($holdings, $certification, $days): void {
            foreach (range(1, self::MORE_HOLDINGS) as $ignored) {
                $holdings->grantFromImport($this->people->person(), $certification, $days->today());
            }
        });
        $rows = [];
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });

        $this->assertCount(self::MORE_HOLDINGS + 1, $rows);
        $this->assertSame($before, $after, 'Fifty more holdings take no read of their own.');
        $this->assertCount(4, $definition->rows($query(), 3), 'A run gives its limit and one row past it.');
    }

    public function test_a_steward_of_one_area_and_an_instructor_for_one_course_are_refused_the_run_a_saved_view_and_a_schedule(): void
    {
        $keeper = $this->keeper();
        $area = (string) $this->callOperation('POST', '/api/v1/areas', ['name' => 'Area '.$this->ids->next()->value], $keeper)->assertStatus(201)->json('id');
        $course = $this->app->make(CourseFixture::class)->forMembers()->public_id;
        $this->grant($keeper, $this->people->person(), $this->certification($keeper, ['areaId' => $area]));
        $this->grant($keeper, $this->people->person(), $this->certification($keeper, ['courseId' => $course]));

        foreach (['steward' => $this->limited(HoldingLimitType::Area, $area), 'instructor' => $this->limited(HoldingLimitType::Course, $course)] as $who => $limited) {
            $this->assertCount(1, (array) $this->callOperation('GET', '/api/v1/certificationHoldings', null, $limited)->assertStatus(200)->json('items'), "The list gives the {$who} their own.");
            $this->callOperation('POST', '/api/v1/reports/certificationHoldingList/runs', [], $limited)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view');
            $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'certificationHoldingList', 'name' => 'Holdings'], [...$limited, 'Idempotency-Key' => $this->ids->next()->value])
                ->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view');
            $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'certificationHoldingList', 'frequency' => 'daily', 'roleId' => $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView])->public_id], [...$limited, 'Idempotency-Key' => $this->ids->next()->value])
                ->assertStatus(403)->assertJsonPath('error.permission', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view');
        }
    }

    public function test_a_caller_who_may_not_see_a_holders_name_is_given_no_row_of_them(): void
    {
        $keeper = $this->keeper();
        $id = $this->certification($keeper);
        $this->grant($keeper, $this->people->person(name: 'Hidden Example'), $id);
        [, $blind] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView]);

        $this->assertSame([], $this->callOperation('GET', '/api/v1/certificationHoldings?certificationId='.$id, null, $blind)->assertStatus(200)->json('items'), 'The list names nobody to them.');
        $response = $this->runReport(['certificationId' => $id], $blind);
        $this->assertSame([], $this->rows($response));
        $this->assertStringNotContainsString('Hidden Example', (string) $response->getContent());
        $this->assertSame(['Hidden Example'], array_column($this->rows($this->runReport(['certificationId' => $id], $this->viewer())), 'person'), 'A caller who sees names is given the row.');
    }

    public function test_a_caller_without_the_permission_or_holding_it_for_their_own_alone_is_refused(): void
    {
        $keeper = $this->keeper();
        $holder = $this->people->person();
        $this->grant($keeper, $holder, $this->certification($keeper));
        [, $reportsAlone] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        [, $own] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $holder);

        foreach ([$reportsAlone, $own] as $caller) {
            $this->callOperation('GET', '/api/v1/certificationHoldings', null, $caller)->assertStatus(403);
            $this->callOperation('POST', '/api/v1/reports/certificationHoldingList/runs', [], $caller)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view');
        }
    }

    /**
     * Call an operation, as the base class does, forgetting the list's and the certifications' form requests after it.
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
        foreach (self::CERTIFICATION_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in who defines, grants and revokes certifications and makes areas, everywhere, and
     * sees the people they grant to. Signed in afresh after the clock moves.
     *
     * @return array<string, string>
     */
    private function keeper(): array
    {
        [, $headers] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationHoldingCreate, Permission::CertificationsCertificationHoldingRevoke, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::AccessAreaCreate, Permission::AccessAreaDelete, Permission::AccessAreaEdit]);

        return $headers;
    }

    /**
     * A person signed in who runs reports and views every holding and every person's name.
     *
     * @return array<string, string>
     */
    private function viewer(): array
    {
        [, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        return $headers;
    }

    /**
     * A person signed in who views the holdings of one area's or one course's certifications alone, sees
     * people's names, and runs reports and makes views and schedules everywhere.
     *
     * @param  HoldingLimitType  $type  The type of record the holding is limited to.
     * @param  string  $recordId  The record.
     * @return array<string, string>
     */
    private function limited(HoldingLimitType $type, string $recordId): array
    {
        [$person, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Certifications ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Limited '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system(), new HoldingLimit($type, $recordId)));

        return $headers;
    }

    /**
     * Define a certification through the operation.
     *
     * @param  array<string, string>  $as  The keeper's headers.
     * @param  array<string, mixed>  $fields  Its fields beside a name of its own.
     * @return string Its id.
     */
    private function certification(array $as, array $fields = []): string
    {
        return (string) $this->callOperation('POST', '/api/v1/certifications', ['name' => 'Certification '.$this->ids->next()->value, ...$fields], $as)->assertStatus(201)->json('id');
    }

    /**
     * Grant a person a certification through the operation.
     *
     * @param  array<string, string>  $as  The keeper's headers.
     * @param  Person  $person  The person.
     * @param  string  $certificationId  The certification.
     * @return TestResponse<Response>
     */
    private function grant(array $as, Person $person, string $certificationId): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/certificationHoldings', ['certificationId' => $certificationId, 'note' => 'Checked one to one at the machine.'], $as)->assertStatus(200);
    }

    /**
     * Today as the organization counts it, `Y-m-d`, some days on.
     *
     * @param  int  $offset  How many days on; negative for before.
     */
    private function day(int $offset = 0): string
    {
        return $this->app->make(MembershipDays::class)->dayOf(now()->addDays($offset));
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
        $response = $this->callOperation('POST', '/api/v1/reports/certificationHoldingList/runs', $filters === [] ? [] : ['parameters' => $filters], $headers)->assertStatus(202);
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
