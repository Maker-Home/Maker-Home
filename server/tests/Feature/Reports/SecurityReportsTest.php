<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\Areas\Area;
use App\Models\Permissions\RoleGrant;
use App\Services\Areas\Areas;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\HoldingUses;
use App\Services\Permissions\RoleGrantService;
use App\Services\RateLimits\SecurityEvents;
use App\Support\ActedBy;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\HoldingRef;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;

/**
 * The two reports of system and security (docs/design.md REP-4, SEC-7, SEC-28, PRM-8): the refusals and
 * limits counted in a period, each type and rate limit class with its refusals added up over the events
 * last counted in the period and the sources they came from, naming no subject; and every role given that
 * counts now, with its person, what it is limited to, when it was given and last used, an ended one left
 * out and a holder whose name the caller may not see in no row.
 *
 * The clock is stopped at a moment of this test's own, far from where other tests count, so a period's
 * events are this test's alone; holdings are looked for by their person's id.
 */
final class SecurityReportsTest extends ReportsTestCase
{
    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->days = $this->app->make(MembershipDays::class);
        $this->travelTo(CarbonImmutable::now()->addYears(5)->addDays(random_int(1, 3000))->setTime(12, 0));
    }

    public function test_security_events_add_up_each_type_s_rows_last_counted_in_the_period_and_name_no_subject(): void
    {
        $events = $this->app->make(SecurityEvents::class);
        $old = 'old-'.$this->ids->next()->value;
        $first = 'first-'.$this->ids->next()->value;
        $second = 'second-'.$this->ids->next()->value;
        $this->travel(-3)->days();
        $events->countOverLimit(RateLimitClass::Admin, CountedBy::Address, $old, CarbonImmutable::now()->addMinute());
        $this->travel(3)->days();
        $ends = CarbonImmutable::now()->addMinute();
        foreach ([$first, $first, $first, $second] as $subject) {
            $events->countOverLimit(RateLimitClass::Admin, CountedBy::Address, $subject, $ends);
        }
        $events->countOverLimit(RateLimitClass::SignIn, CountedBy::Address, $first, $ends);
        $events->countRefusal(SecurityEventType::WrongPassword, $first);
        $events->countRefusal(SecurityEventType::WrongPassword, $first);
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::SystemRateLimitView]);

        $response = $this->runReport('securityEvents', ['from' => $this->day(-1), 'to' => $this->day(0), 'comparePrevious' => true], $admin);

        $this->assertSame([
            ['type' => 'Over a rate limit', 'rateLimit' => 'admin', 'refusals' => 4, 'sources' => 2],
            ['type' => 'Wrong password', 'rateLimit' => null, 'refusals' => 2, 'sources' => 1],
            ['type' => 'Over a rate limit', 'rateLimit' => 'signIn', 'refusals' => 1, 'sources' => 1],
        ], $this->rows($response), 'A row last counted before the period is left out.');
        $this->assertSame([['column' => 'refusals', 'value' => 1, 'currency' => null], ['column' => 'sources', 'value' => 1, 'currency' => null]], self::withoutTags($response->json('result.previousTotals')), 'The period before counts the older row.');
        foreach ([$old, $first, $second] as $subject) {
            $this->assertStringNotContainsString($subject, (string) $response->getContent(), 'No subject is named.');
        }
    }

    public function test_admin_roles_lists_each_role_given_that_counts_with_its_limit_and_last_use_and_leaves_out_an_ended_one(): void
    {
        $area = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->app->make(Areas::class)->create('Shop '.$this->ids->next()->value, null, null));
        $this->assertInstanceOf(Area::class, $area);
        $holder = $this->people->person();
        $steward = $this->role([Permission::AccessToolView]);
        $short = $this->role([Permission::AccessToolView]);
        $grants = $this->app->make(RoleGrantService::class);
        $given = $grants->give($holder, $steward, null, ActedBy::system(), new HoldingLimit(HoldingLimitType::Area, $area->public_id));
        $this->assertInstanceOf(RoleGrant::class, $given);
        $this->assertInstanceOf(RoleGrant::class, $grants->give($holder, $short, CarbonImmutable::now()->addDay(), ActedBy::system()));
        $this->travel(2)->days();
        $this->app->make(HoldingUses::class)->stamp($holder->publicId(), [HoldingRef::roleGrant($given->id)]);
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::SystemRoleView, Permission::MembersPersonView, Permission::ReportsPersonalDataExport, Permission::AccessAreaView]);
        [, $areaBlind] = $this->signedIn([Permission::ReportsReportRun, Permission::SystemRoleView, Permission::MembersPersonView, Permission::ReportsPersonalDataExport]);
        [, $nameless] = $this->signedIn([Permission::ReportsReportRun, Permission::SystemRoleView, Permission::ReportsPersonalDataExport]);

        $response = $this->runReport('adminRoles', [], $admin);

        $rows = array_values(array_filter((array) $response->json('result.rows'), static fn (array $row): bool => $row['personId'] === $holder->public_id));
        $this->assertCount(1, $rows, 'A role that has ended is left out.');
        $this->assertSame([
            'person' => $holder->display_name,
            'role' => $steward->name,
            'limitedTo' => 'Area',
            'area' => $area->name,
            'course' => null,
            'mailingList' => null,
            'givenOn' => $this->day(-2),
            'endsOn' => null,
            'lastUsed' => $this->day(0),
        ], ApiTestCase::withoutTags(array_column((array) $rows[0]['cells'], 'value', 'column')));
        $blind = array_values(array_filter((array) $this->runReport('adminRoles', [], $areaBlind)->json('result.rows'), static fn (array $row): bool => $row['personId'] === $holder->public_id));
        $cells = array_column((array) $blind[0]['cells'], 'value', 'column');
        $this->assertSame(['Area', null], [$cells['limitedTo'], $cells['area']], 'A reader who does not see areas is told the role is limited to an area, and not which.');
        $this->assertNotContains($holder->public_id, array_column((array) $this->runReport('adminRoles', [], $nameless)->json('result.rows'), 'personId'), 'A holder whose name the caller may not see is in no row.');
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days on; a negative count goes back.
     */
    private function day(int $days): string
    {
        return $this->days->dayOf(CarbonImmutable::now()->addDays($days));
    }

    /**
     * Run a report through its operation, answered as declared.
     *
     * @param  string  $report  Its key.
     * @param  array<string, mixed>  $body  The period, and anything else asked.
     * @param  array<string, string>  $as  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(string $report, array $body, array $as): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $as)->assertStatus(202);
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
}
