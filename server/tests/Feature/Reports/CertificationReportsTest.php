<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Permission;
use App\Jobs\Reports\SendReportSchedules;
use App\Models\Areas\Area;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Services\Permissions\RoleGrantService;
use App\Services\Reports\Certifications\ToolCertifiedMembersReport;
use App\Support\Access\AccessQuestion;
use App\Support\ActedBy;
use App\Support\Reports\ReportQuery;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The certification reports (docs/design.md REP-4, REP-2, REP-9, CERT-6): holders by certification counts
 * each certification's holdings by where they stand on the day, every certification on file listed, and a
 * past day counts what stood then, a revoked holding staying revoked beside a later one; the grants are
 * counted by month, certification, method and granter, a grant by hand naming its granter and one brought
 * in by the import naming nobody, and the period before is the same report run over it; the members
 * certified for a tool are those in good standing or grace who hold what the access check asks there, by
 * its own rule, as it stands when the report is run, which takes no day, whose scheduled send names
 * the moment it was run, and whose statements do not grow with the tools; and the rule asked for many people at once answers as the access check answers
 * each, at tools and areas, in service or not, for every standing a holding can have.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class CertificationReportsTest extends CertificationReportsTestCase
{
    public function test_holders_by_certification_counts_each_holding_by_where_it_stands_on_the_day(): void
    {
        $keeper = $this->keeper();
        $expiring = $this->certification($keeper, self::EXPIRING);
        $this->grant($keeper, $this->people->person(), $expiring);
        $this->travel(10)->days();
        $this->grant($this->keeper(), $this->people->person(), $expiring);
        $this->travel(15)->days();
        $keeper = $this->keeper();
        $this->grant($keeper, $this->people->person(), $expiring);
        $revoked = $this->grant($keeper, $this->people->person(), $expiring);
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$revoked.'/revoke', ['reason' => 'Left the shop rules.'], $keeper)->assertStatus(200);
        $this->travel(22)->days();
        $keeper = $this->keeper();
        $this->grant($keeper, $this->people->person(), $expiring);
        $unheld = $this->certification($keeper);
        $admin = $this->viewer();

        $today = $this->rowsOf($this->runReport('certificationHolders', [], $admin), [$expiring, $unheld]);
        $this->assertSame(self::byName([
            ['personId' => null, 'certification' => $expiring->name, 'current' => 1, 'dueForRenewal' => 1, 'expired' => 1, 'lapsed' => 1, 'revoked' => 1],
            ['personId' => null, 'certification' => $unheld->name, 'current' => 0, 'dueForRenewal' => 0, 'expired' => 0, 'lapsed' => 0, 'revoked' => 0],
        ]), self::byName($today), 'Each holding is counted once, by where it stands today, and a certification nobody holds is listed.');

        $past = $this->rowsOf($this->runReport('certificationHolders', ['on' => $this->day(-12)], $admin), [$expiring, $unheld]);
        $this->assertSame([
            ['personId' => null, 'certification' => $expiring->name, 'current' => 1, 'dueForRenewal' => 1, 'expired' => 1, 'lapsed' => 0, 'revoked' => 1],
        ], $past, 'A past day counts the holdings on file then, each as it stood, and not a certification defined after.');
    }

    public function test_the_grants_are_counted_by_month_certification_method_and_granter_and_an_import_names_nobody(): void
    {
        $granter = $this->people->person(name: 'Granting Example');
        $keeper = $this->keeper($granter);
        $certification = $this->certification($keeper);
        $this->grant($keeper, $this->people->person(), $certification);
        $this->grant($keeper, $this->people->person(), $certification);
        $this->imported($this->people->person(), $certification);
        $month = substr($this->day(), 0, 7);

        $rows = $this->rowsOf($this->runReport('certificationGrants', ['from' => $this->day(), 'to' => $this->day()], $this->viewer()), [$certification]);

        $this->assertSame([
            ['personId' => $granter->public_id, 'month' => $month, 'certification' => $certification->name, 'method' => 'hand', 'grantedBy' => 'Granting Example', 'grants' => 2],
            ['personId' => null, 'month' => $month, 'certification' => $certification->name, 'method' => 'import', 'grantedBy' => null, 'grants' => 1],
        ], $rows);
    }

    public function test_the_period_before_of_the_grants_is_the_report_run_over_it(): void
    {
        $keeper = $this->keeper();
        $certification = $this->certification($keeper);
        $this->grant($keeper, $this->people->person(), $certification);
        $this->travel(7)->days();
        $admin = $this->viewer();

        $compared = $this->runReport('certificationGrants', ['from' => $this->day(-4), 'to' => $this->day(), 'comparePrevious' => true], $admin);
        $before = $this->runReport('certificationGrants', ['from' => $this->day(-9), 'to' => $this->day(-5)], $admin);

        $this->assertSame([], $this->rowsOf($compared, [$certification]), 'The grant is not in the period.');
        $this->assertSame([1], array_column($this->rowsOf($before, [$certification]), 'grants'));
        $this->assertSame(ApiTestCase::withoutTags($before->json('result.totals')), ApiTestCase::withoutTags($compared->json('result.previousTotals')));
    }

    public function test_members_certified_for_a_tool_hold_its_own_certification_and_the_buildings_required_one_and_are_in_good_standing_or_grace(): void
    {
        [$saw, $bench] = $this->workshop()['tools'];

        $this->assertSame(self::byKey([$saw->name => 2, $bench->name => 3]), $this->certifiedOf($this->runReport('toolCertifiedMembers', [], $this->viewer()), [$saw, $bench]), 'The saw counts the members holding both, in good standing and in grace, and not one missing either or a lapsed one; the bench, which lists none of its own, counts those holding the building\'s.');
    }

    public function test_members_certified_for_each_tool_are_read_in_the_same_statements_for_two_tools_and_for_eight(): void
    {
        $this->workshop();
        // The first read also asks once whether a table is there yet, which is kept for the rest of the run.
        $this->statementsOfToolCertifiedMembers();
        $few = $this->statementsOfToolCertifiedMembers();

        $keeper = $this->keeper();
        $building = $this->area($keeper);
        $required = $this->certification($keeper);
        $this->requiredAt($keeper, $building, [$required]);
        $room = $this->area($keeper, $building);
        foreach ([$building, $room, $room] as $areaId) {
            $this->tool($keeper, $this->area($keeper, $areaId), [$this->certification($keeper), $this->certification($keeper)]);
        }
        $this->tool($keeper, $room, []);
        $this->tool($keeper, $building, [$required]);
        $this->tool($keeper, $this->area($keeper), [$this->certification($keeper)]);

        $this->assertSame($few, $this->statementsOfToolCertifiedMembers(), 'Six more tools, in areas at three levels, read in the same statements.');
    }

    public function test_members_certified_for_each_tool_read_the_present_and_take_no_day(): void
    {
        $admin = $this->viewer();

        $this->assertSame('now', $this->callOperation('GET', '/api/v1/reports/toolCertifiedMembers', null, $admin)->assertStatus(200)->json('period'));
        $this->callOperation('POST', '/api/v1/reports/toolCertifiedMembers/runs', ['on' => $this->day(-1)], $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['on']]]);
        $run = $this->runReport('toolCertifiedMembers', [], $admin);
        $this->assertSame([$this->day(), $this->day()], [$run->json('from'), $run->json('to')], 'It is run for the moment it is asked.');
    }

    public function test_a_scheduled_send_of_members_certified_for_each_tool_says_the_moment_it_was_run(): void
    {
        $this->realNotifier();
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView]);
        [, $maker] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::CertificationsCertificationHoldingView]);
        $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'toolCertifiedMembers', 'frequency' => 'daily', 'roleId' => $role->public_id], [...$maker, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201);
        $holder = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, DB::transaction(fn (): object => $this->app->make(RoleGrantService::class)->grantRole($holder, $role, null, ActedBy::system())));
        $this->travel(1)->days();
        $this->useRealActors();

        $this->runScheduled(SendReportSchedules::class);

        $told = $this->outbox->to($this->emailOf($holder));
        $this->assertCount(1, $told);
        $moment = now()->setTimezone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE))->format('Y-m-d H:i');
        $this->assertStringContainsString('for '.$moment, $told[0]->text, 'The notice names the moment of the run, not a day before it.');
    }

    public function test_a_revoked_holding_stays_revoked_and_a_grant_after_it_is_a_holding_of_its_own(): void
    {
        $keeper = $this->keeper();
        $certification = $this->certification($keeper);
        $person = $this->people->person();
        $first = $this->grant($keeper, $person, $certification);
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$first.'/revoke', ['reason' => 'Left the shop rules.'], $keeper)->assertStatus(200);
        $this->travel(5)->days();
        $this->assertNotSame($first, $this->grant($this->keeper(), $person, $certification), 'A grant after a revocation starts a new holding and undoes nothing.');
        $admin = $this->viewer();

        $between = $this->rowsOf($this->runReport('certificationHolders', ['on' => $this->day(-2)], $admin), [$certification]);
        $today = $this->rowsOf($this->runReport('certificationHolders', [], $admin), [$certification]);

        $this->assertSame([[0, 1]], array_map(static fn (array $row): array => [$row['current'], $row['revoked']], $between), 'A day between the revocation and the new grant shows it revoked.');
        $this->assertSame([[1, 1]], array_map(static fn (array $row): array => [$row['current'], $row['revoked']], $today), 'Today shows both holdings.');
    }

    #[Group('slow')]
    public function test_the_certification_step_asked_for_many_people_answers_as_the_access_check_answers_each(): void
    {
        $keeper = $this->keeper();
        $building = $this->area($keeper);
        $shop = $this->area($keeper, $building);
        $door = $this->certification($keeper);
        $sawing = $this->certification($keeper, self::EXPIRING);
        $turning = $this->certification($keeper);
        $old = $this->certification($keeper);
        $this->requiredAt($keeper, $building, [$door]);
        $saw = $this->tool($keeper, $shop, [$sawing]);
        $lathe = $this->tool($keeper, $shop, [$turning, $old]);
        $bench = $this->tool($keeper, $building, []);
        $loose = $this->stored(Tool::class)->where('public_id', (string) $this->callOperation('POST', '/api/v1/tools', ['name' => 'Tool '.$this->ids->next()->value], $keeper)->assertStatus(201)->json('id'))->firstOrFail();
        $lapsed = $this->people->person();
        $expired = $this->people->person();
        $due = $this->people->person();
        $this->grant($keeper, $lapsed, $sawing);
        $this->travel(10)->days();
        $this->grant($this->keeper(), $expired, $sawing);
        $this->travel(15)->days();
        $this->grant($this->keeper(), $due, $sawing);
        $this->travel(22)->days();
        $keeper = $this->keeper();
        $current = $this->people->person();
        $revoked = $this->people->person();
        $turner = $this->people->person();
        $oldOnly = $this->people->person();
        $nothing = $this->people->person();
        $doorOnly = $this->people->person();
        $this->grant($keeper, $current, $sawing);
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$this->grant($keeper, $revoked, $sawing).'/revoke', ['reason' => 'Left the shop rules.'], $keeper)->assertStatus(200);
        $this->grant($keeper, $turner, $turning);
        $this->grant($keeper, $oldOnly, $old);
        foreach ([$lapsed, $expired, $due, $current, $revoked, $turner, $oldOnly, $doorOnly] as $person) {
            $this->grant($keeper, $person, $door);
        }
        $this->callOperationFromRead('PUT', '/api/v1/tools/'.$lathe->public_id.'/requirements', ['certificationIds' => [$turning->public_id]], $keeper)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$old->public_id, null, $keeper)->assertStatus(200);
        $people = [$lapsed, $expired, $due, $current, $revoked, $turner, $oldOnly, $nothing, $doorOnly];
        $destinations = [$saw, $lathe, $bench, $loose, $this->stored(Area::class)->where('public_id', $shop)->firstOrFail(), $this->stored(Area::class)->where('public_id', $building)->firstOrFail()];
        $decision = $this->app->make(AccessDecision::class);
        $at = now()->toDateTimeImmutable();

        $seen = [];
        foreach ($destinations as $destination) {
            $together = $decision->certifiedAmong($destination, $people, $at);
            foreach ([true, false] as $inService) {
                foreach ($people as $person) {
                    $alone = $decision->decide(new AccessQuestion($person, $at, $inService, null, AccessCredentialType::Badge, 1, $destination));
                    $certified = in_array($person->id, $together, true);
                    $this->assertSame($alone->shortfalls === [], $certified, "The two agree for person {$person->id} at {$destination->name}, in service or not.");
                    $seen[$certified ? 'certified' : 'not'] = true;
                }
            }
        }
        $this->assertCount(2, $seen, 'The sample holds people certified and people not.');
        $this->assertSame([$due->id, $current->id], $decision->certifiedAmong($saw, $people, $at), 'At the saw: due for renewal and current count; expired, lapsed and revoked do not.');
        $this->assertSame(array_values(array_diff(array_map(static fn (Person $person): int => $person->id, $people), [$nothing->id])), $decision->certifiedAmong($bench, $people, $at), 'At the bench the building\'s required one alone is asked.');
        $this->assertSame([$turner->id], $decision->certifiedAmong($lathe, $people, $at), 'At the lathe its own, beside the building\'s and one of the shop\'s.');
        $this->assertCount(count($people), $decision->certifiedAmong($loose, $people, $at), 'A tool in no area that lists nothing asks nothing.');
    }

    /**
     * Some counts in the order of their keys.
     *
     * @param  array<string, int>  $counts  The counts.
     * @return array<string, int>
     */
    private static function byKey(array $counts): array
    {
        ksort($counts, SORT_STRING);

        return $counts;
    }

    /**
     * Some rows keyed by their certification's name, in the order of the keys.
     *
     * @param  list<array<string, mixed>>  $rows  The rows.
     * @return array<string, array<string, mixed>>
     */
    private static function byName(array $rows): array
    {
        $keyed = array_column($rows, null, 'certification');
        ksort($keyed, SORT_STRING);

        return $keyed;
    }

    /**
     * How many statements the rows of members certified for each tool take, read now.
     */
    private function statementsOfToolCertifiedMembers(): int
    {
        $report = $this->app->make(ToolCertifiedMembersReport::class);
        $query = new ReportQuery($this->day(), $this->day(), new \DateTimeImmutable);
        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $before = $statements;
        $report->rows($query, 1000);

        return $statements - $before;
    }

    /**
     * A building that marks one certification as required, a shop inside it, a saw in the shop that lists
     * one of its own and a bench in the building that lists none; and five people: two in good standing,
     * holding both or one alone, one holding the building's alone, one in grace and one lapsed, each of
     * those two holding both.
     *
     * @return array{tools: list<Tool>, people: list<Person>}
     */
    private function workshop(): array
    {
        $keeper = $this->keeper();
        $building = $this->area($keeper);
        $shop = $this->area($keeper, $building);
        $door = $this->certification($keeper);
        $sawing = $this->certification($keeper);
        $this->requiredAt($keeper, $building, [$door]);
        $saw = $this->tool($keeper, $shop, [$sawing]);
        $bench = $this->tool($keeper, $building, []);
        $holder = fn (Membership $membership): Person => $this->stored(Person::class)->findOrFail($membership->person_id);
        $both = $holder($this->fixture->inGoodStanding());
        $sawOnly = $holder($this->fixture->inGoodStanding());
        $doorOnly = $holder($this->fixture->inGoodStanding());
        $grace = $holder($this->fixture->inGrace());
        $lapsed = $holder($this->fixture->lapsed());
        foreach ([[$both, [$door, $sawing]], [$sawOnly, [$sawing]], [$doorOnly, [$door]], [$grace, [$door, $sawing]], [$lapsed, [$door, $sawing]]] as [$person, $certifications]) {
            foreach ($certifications as $certification) {
                $this->grant($keeper, $person, $certification);
            }
        }

        return ['tools' => [$saw, $bench], 'people' => [$both, $sawOnly, $doorOnly, $grace, $lapsed]];
    }
}
