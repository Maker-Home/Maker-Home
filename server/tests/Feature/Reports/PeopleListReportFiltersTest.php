<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\MembershipDays;
use App\Services\Programs\Programs;
use App\Support\Certifications\CertificationDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SessionFixture;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Sessions\SetUpForSessions;

/**
 * The people's report takes every filter and order of the list of people (docs/design.md REP-3, ADM-1,
 * API-5), through the whole API layer: for each filter it keeps exactly the people the list keeps, words
 * found in the email address among them, and in an order it gives them as the list does. Who registered
 * for a session of a program, who has or has not completed one, who holds what entry requires and a coming
 * registration keep the rows the list keeps, and each asks for everyone what the list asks; a program not
 * on record finds no row.
 */
final class PeopleListReportFiltersTest extends ReportsTestCase
{
    /** What lets the caller filter the list of people on every field. */
    private const array SEES_EVERY_FILTER = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MoneyPaymentMethodView];

    public function test_the_peoples_report_keeps_to_each_filter_of_the_list_as_the_list_does(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $member = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        $suspended = $this->people->suspended();
        $signsIn = $this->people->withSignIn();
        $plan = $this->stored(Plan::class)->whereKey($membership->plan_id)->sole();
        [, $as] = $this->signedIn(self::SEES_EVERY_FILTER);
        $made = [$member->public_id, $suspended->public_id, $signsIn->public_id];
        $filters = [
            'search' => [$member->display_name, [$member]],
            'status' => ['good', [$member]],
            'planId' => [$plan->public_id, [$member]],
            'suspended' => ['true', [$suspended]],
            'hasSignIn' => ['true', [$signsIn]],
            'savedMethod' => ['none', [$member, $suspended, $signsIn]],
        ];

        foreach ($filters as $filter => [$value, $kept]) {
            $expected = array_map(static fn (Person $person): string => $person->public_id, $kept);
            $listed = array_values(array_intersect($this->listed($as, [$filter => $value]), $made));
            $reported = array_values(array_intersect($this->reported($as, [$filter => $value]), $made));
            $this->assertEqualsCanonicalizing($expected, $listed, "The list kept to {$filter}.");
            $this->assertEqualsCanonicalizing($listed, $reported, "The report kept to {$filter} as the list is.");
        }
        $this->assertEqualsCanonicalizing([$member->public_id, $signsIn->public_id], array_values(array_intersect($this->reported($as, ['suspended' => 'false']), $made)));
    }

    public function test_a_programs_registrants_who_completed_it_what_entry_requires_and_a_coming_registration_keep_what_the_list_keeps(): void
    {
        [$program, $certification, $class] = $this->classOfACourse();
        $admin = $this->people->withSignIn();
        [$completed, $registered, $elsewhere] = [$this->people->person(), $this->people->person(), $this->people->person()];
        foreach ([$completed, $registered] as $person) {
            $this->app->make(RegistrationFixture::class)->byAdmin($class, $person, $admin);
        }
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($completed, $certification, $this->app->make(MembershipDays::class)->today()));
        [, $as] = $this->signedIn([...self::SEES_EVERY_FILTER, Permission::MembersFreeMonthGrantView, Permission::CertificationsCertificationHoldingView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView]);
        $made = [$completed->public_id, $registered->public_id, $elsewhere->public_id];
        $filters = [
            [['registeredForProgramId' => $program->public_id], [$completed, $registered]],
            [['completedProgramId' => $program->public_id], [$completed]],
            [['notCompletedProgramId' => $program->public_id], [$registered, $elsewhere]],
            [['hasComingRegistration' => 'true'], [$completed, $registered]],
            [['hasComingRegistration' => 'false'], [$elsewhere]],
            [['holdsCertificationsToEnter' => 'true'], null],
            [['holdsCertificationsToEnter' => 'false'], null],
        ];

        foreach ($filters as [$query, $kept]) {
            $what = http_build_query($query);
            $listed = array_values(array_intersect($this->listed($as, $query), $made));
            if ($kept !== null) {
                $this->assertEqualsCanonicalizing(array_map(static fn (Person $person): string => $person->public_id, $kept), $listed, "The list kept to {$what}.");
            }
            $this->assertEqualsCanonicalizing($listed, array_values(array_intersect($this->reported($as, $query), $made)), "The report kept to {$what} as the list is.");
        }
        $this->assertSame([], $this->reported($as, ['notCompletedProgramId' => $this->unknownId()->value]), 'A program not on record finds nobody.');
    }

    public function test_a_run_given_a_program_its_completion_what_entry_requires_or_a_coming_registration_asks_what_each_asks_for_everyone(): void
    {
        [$program] = $this->classOfACourse();
        $asks = [
            'completedProgramId' => [$program->public_id, Permission::CertificationsCertificationHoldingView],
            'notCompletedProgramId' => [$program->public_id, Permission::CertificationsCertificationHoldingView],
            'holdsCertificationsToEnter' => ['true', Permission::CertificationsCertificationHoldingView],
            'hasComingRegistration' => ['true', Permission::EventsRegistrationView],
        ];
        $every = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::ReportsReportRunExportPersonalData, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::CertificationsCertificationHoldingView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView];
        $report = $this->callOperation('GET', '/api/v1/reports/peopleList', null, $this->signedIn($every)[1])->assertStatus(200);
        $declared = array_column((array) $report->json('parameters'), 'requiredPermissions', 'name');

        foreach ($asks as $name => [$value, $permission]) {
            $this->assertContains($permission->value, $declared[$name], "{$name} asks {$permission->value}.");
            // A key holds exactly what it is given, so it can lack one permission of an area level a role gives whole.
            $without = KeysAlone::headers(KeysAlone::make($this->app, $this->people, array_values(array_filter($every, static fn (Permission $granted): bool => $granted !== $permission))));
            $parameters = [$name => $value];
            $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => $parameters], $without)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission->value);
            $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['parameters' => $parameters], KeysAlone::headers(KeysAlone::make($this->app, $this->people, $every)))->assertStatus(202);
        }
    }

    public function test_words_are_found_in_the_email_address_as_the_list_finds_them_so_a_list_searched_by_email_exports_the_same(): void
    {
        $person = $this->people->person();
        $local = (string) strstr($this->emailOf($person), '@', true);
        [, $as] = $this->signedIn(self::SEES_EVERY_FILTER);

        $listed = $this->listed($as, ['search' => $local]);
        $this->assertSame([$person->public_id], $listed, 'The list finds the person by their email address.');
        $this->assertSame($listed, $this->reported($as, ['search' => $local]), 'The report keeps to the search as the list does.');
    }

    public function test_the_report_answers_the_permissions_each_parameter_and_order_asks_and_a_run_its_order(): void
    {
        [, $as] = $this->signedIn(self::SEES_EVERY_FILTER);

        $report = $this->callOperation('GET', '/api/v1/reports/peopleList', null, $as)->assertStatus(200);
        $this->assertRespondsAsDeclared($report);
        $asked = array_column((array) $report->json('parameters'), 'requiredPermissions', 'name');
        $this->assertSame(['members.membership.view'], $asked['planId']);
        $this->assertSame(['money.paymentMethod.view'], $asked['savedMethod']);
        $this->assertSame(['members.person.view'], $asked['search']);
        $sorts = array_column((array) $report->json('sorts'), 'requiredPermissions', 'value');
        $this->assertSame(['displayName', '-displayName', 'legalName', '-legalName', 'createdAt', '-createdAt'], array_keys($sorts));
        $this->assertSame([], $sorts['-displayName']);
        $this->assertSame(['members.person.view'], $sorts['legalName']);
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['sort' => '-displayName'], $as)->assertStatus(202)->assertJsonPath('sort', '-displayName');
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $as)->assertStatus(202)->assertJsonPath('sort', null);
    }

    public function test_a_run_in_an_order_of_the_list_gives_its_rows_in_it_and_any_other_order_is_refused(): void
    {
        $made = [$this->people->person()->public_id, $this->people->person()->public_id, $this->people->person()->public_id];
        [, $as] = $this->signedIn(self::SEES_EVERY_FILTER);

        $newestFirst = array_values(array_intersect($this->reported($as, [], '-createdAt'), $made));
        $this->assertSame(array_reverse($made), $newestFirst, 'Newest first.');
        $this->assertSame(array_values(array_intersect($this->listed($as, ['sort' => '-displayName']), $made)), array_values(array_intersect($this->reported($as, [], '-displayName'), $made)), 'By display name, last first, as the list orders it.');
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['sort' => 'colour'], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    /**
     * A program that grants a certification of its own, free and asking no agreement, with a session of it two
     * days from now.
     *
     * @return array{0: Program, 1: Certification, 2: Session}
     */
    private function classOfACourse(): array
    {
        $ground = $this->app->make(SetUpForSessions::class);
        $sessions = $this->app->make(SessionFixture::class);
        $details = $ground->twoPriceProgram($sessions->money(0), $sessions->money(0), $sessions->money(0));
        $program = $this->app->make(Programs::class)->record($details->id);
        $this->assertInstanceOf(Program::class, $program);
        $certification = $this->app->make(Certifications::class)->create(new CertificationDetails('Report completion '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], $program, null));
        $session = $sessions->twoPriceClass($ground->area(), $ground->category(), $details, CarbonImmutable::now()->addDays(2)->setTime(16, 0)->toDateTimeImmutable());

        return [$program, $certification, $session];
    }

    /**
     * The ids of the people the list gives a caller, every page.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, string>  $query  The list's filters and order.
     * @return list<string>
     */
    private function listed(array $as, array $query): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/people?'.http_build_query([...$query, 'limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor])]), null, $as)->assertStatus(200);
            $ids = [...$ids, ...array_map(strval(...), array_column((array) $page->json('items'), 'id'))];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }

    /**
     * The ids of the people a run of the people's report gives a caller, in its order.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, string>  $parameters  The report's parameters.
     * @param  ?string  $sort  Its order.
     * @return list<string>
     */
    private function reported(array $as, array $parameters, ?string $sort = null): array
    {
        $body = ['parameters' => $parameters === [] ? new \stdClass : $parameters, ...($sort === null ? [] : ['sort' => $sort])];
        $run = $this->callOperation('POST', '/api/v1/reports/peopleList/runs', $body, $as)->assertStatus(202)->assertJsonPath('state', 'done');

        return array_map(strval(...), array_column((array) $run->json('result.rows'), 'personId'));
    }
}
