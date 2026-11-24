<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;

/**
 * Who is given the nonmembers who later joined (docs/design.md REP-7, SEC-10, REP-2): the report asks the
 * list of people's permission, and the engine keeps a caller to the people the list of people keeps them
 * to. A caller without the permission is refused; a key that holds it but sees nobody's name is given no
 * row, no name and no count; one that sees names but not memberships is given no row either, since a row
 * tells that its person became a member; and a run for a day before today is refused to a key that does not
 * see the class such a run of the list tells. No role gives the list of people for some people alone, so
 * a key that sees no one's name is the narrowest caller the permission function makes.
 *
 * Its tests take seconds, so are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class EventReportsVisibilityTest extends AttendanceTestCase
{
    #[Group('slow')]
    public function test_a_caller_without_the_permission_to_list_people_is_refused(): void
    {
        [, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsEventView, Permission::EventsEventPublisherView]);

        $this->callOperation('POST', '/api/v1/reports/nonmembersWhoJoined/runs', $this->today(), $as)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.list');
    }

    #[Group('slow')]
    public function test_a_key_that_sees_no_one_s_name_is_given_no_row_and_one_that_does_is_given_each(): void
    {
        $joined = $this->joinedAfterAClass(2);
        $blind = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::ReportsReportRunExportPersonalData]);
        $seeing = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::ReportsReportRunExportPersonalData]);

        $none = $this->runReport($this->today(), $blind);
        foreach ($joined as $person) {
            $this->assertStringNotContainsString($person->display_name, (string) $none->getContent());
            $this->assertStringNotContainsString($person->public_id, (string) $none->getContent());
        }
        $this->assertSame([[], 0], [$none->json('result.rows'), $none->json('result.rowCount')]);

        $given = $this->rowsOf($this->runReport($this->today(), $seeing), $joined);
        $this->assertCount(2, $given);
        foreach ($given as $cells) {
            $this->assertNotNull($cells['memberSince']);
            $this->assertNotNull($cells['plan']);
        }
    }

    #[Group('slow')]
    public function test_a_key_that_sees_names_but_not_memberships_is_given_no_row(): void
    {
        $joined = $this->joinedAfterAClass(1);
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);

        $response = $this->runReport($this->today(), $key);

        $this->assertSame([], $this->rowsOf($response, $joined));
        $this->assertStringNotContainsString($joined[0]->display_name, (string) $response->getContent());
    }

    #[Group('slow')]
    public function test_a_period_before_today_is_refused_to_a_key_that_does_not_see_people_for_everyone(): void
    {
        $days = $this->app->make(MembershipDays::class);
        $blind = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::ReportsReportRunExportPersonalData]);
        $seeing = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::ReportsReportRunExportPersonalData]);
        $before = ['from' => $days->dayOf($this->today->subDays(5)->setTime(12, 0)), 'to' => $days->dayOf($this->today->subDay()->setTime(12, 0))];

        $this->callOperation('POST', '/api/v1/reports/nonmembersWhoJoined/runs', $before, $blind)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.view');
        $this->assertSame(202, $this->callOperation('POST', '/api/v1/reports/nonmembersWhoJoined/runs', $before, $seeing)->getStatusCode());
    }

    /**
     * Some nonmembers registered for a class ten days from now, each of whom joined after it, the clock
     * left a few days after they joined.
     *
     * @param  int  $count  How many.
     * @return list<Person>
     */
    private function joinedAfterAClass(int $count): array
    {
        $event = $this->twoPriceClass();
        $people = [];
        for ($index = 0; $index < $count; $index++) {
            $people[] = $this->visitorAt($event);
        }
        $this->travelTo($this->at(25));
        foreach ($people as $person) {
            $this->fixture->inGoodStanding(holder: $person);
        }

        return $people;
    }

    /**
     * A nonmember with a saved method who signed the agreement, registered for a class, their seat paid.
     *
     * @param  Event  $event  The class.
     */
    private function visitorAt(Event $event): Person
    {
        $person = $this->people->withSignIn();
        $this->savedFake($person, $this->plugin, 'succeeded');
        $this->signAgreement($person);
        $this->registrations->registered($event, $person);
        $this->work();

        return $person;
    }

    /**
     * The period from the test's first day to today.
     *
     * @return array{from: string, to: string}
     */
    private function today(): array
    {
        $days = $this->app->make(MembershipDays::class);

        return ['from' => $days->dayOf($this->today->setTime(12, 0)), 'to' => $days->today()];
    }

    /**
     * Run the report, answered as declared and done.
     *
     * @param  array<string, string>  $days  The period.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $days, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/nonmembersWhoJoined/runs', $days, $headers);
        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertAnswersAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * The cells of a run's rows of some people, by their public ids.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @param  list<Person>  $people  The people.
     * @return array<string, array<string, mixed>>
     */
    private function rowsOf(TestResponse $response, array $people): array
    {
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            if (in_array($row['personId'], $ids, true)) {
                $rows[(string) $row['personId']] = array_column((array) $row['cells'], 'value', 'column');
            }
        }

        return $rows;
    }

    /**
     * A key made through the operation by an admin who holds what it is given and may give it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that names it.
     */
    private function key(array $permissions): array
    {
        $held = [];
        foreach ([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions] as $permission) {
            $held[$permission->value] = $permission;
        }
        [, $admin] = $this->signedIn(array_values($held));
        $key = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }
}
