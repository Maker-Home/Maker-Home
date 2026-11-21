<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\RosterScope;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Courses\Courses;
use App\Services\Memberships\MembershipDays;
use App\Support\Certifications\CertificationFacts;
use App\Support\Courses\CourseChange;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Events\SetUpForEvents;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The people's report takes every filter and order of the list of people (docs/design.md REP-3, ADM-1,
 * API-5), through the whole API layer: for each filter it keeps exactly the people the list keeps, words
 * found in the email address among them, and in an order it gives them as the list does. A course, who
 * completed it, who holds what entry requires and a coming registration keep the rows the list keeps, and
 * each asks for everyone what the list asks: whether they completed a course is asked only with a course
 * on record, or no row is found.
 */
final class PeopleListReportFiltersTest extends ReportsTestCase
{
    /** What lets the caller filter the list of people on every field. */
    private const array SEES_EVERY_FILTER = [Permission::ReportsReportRun, Permission::MembersPersonList, Permission::MembersPersonView, Permission::MoneyPaymentMethodView];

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
            'standing' => ['good', [$member]],
            'planId' => [$plan->public_id, [$member]],
            'suspended' => ['true', [$suspended]],
            'hasSignIn' => ['true', [$signsIn]],
            'hasChatAccount' => ['false', [$member, $suspended, $signsIn]],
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

    public function test_a_course_who_completed_it_what_entry_requires_and_a_coming_registration_keep_what_the_list_keeps(): void
    {
        [$course, $certification, $class] = $this->classOfACourse();
        $admin = $this->people->withSignIn();
        [$completed, $registered, $elsewhere] = [$this->people->person(), $this->people->person(), $this->people->person()];
        foreach ([$completed, $registered] as $person) {
            $this->app->make(RegistrationFixture::class)->byAdmin($class, $person, $admin);
        }
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($completed, $certification, $this->app->make(MembershipDays::class)->today()));
        [, $as] = $this->signedIn([...self::SEES_EVERY_FILTER, Permission::MembersMembershipView, Permission::CertificationsHoldingView, Permission::EventsRegistrationViewAll]);
        $made = [$completed->public_id, $registered->public_id, $elsewhere->public_id];
        $filters = [
            [['course' => $course->public_id], [$completed, $registered]],
            [['course' => $course->public_id, 'courseCompleted' => 'true'], [$completed]],
            [['course' => $course->public_id, 'courseCompleted' => 'false'], [$registered]],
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
        $this->assertSame([], $this->reported($as, ['courseCompleted' => 'true']), 'Whether they completed a course is asked with one.');
        $this->assertSame([], $this->reported($as, ['course' => $this->unknownId()->value]), 'A course not on record finds nobody.');
    }

    public function test_a_course_whose_instructors_see_the_members_not_completed_keeps_those_in_good_standing_as_the_list_does(): void
    {
        [$course] = $this->classOfACourse();
        $changed = $this->app->make(Courses::class)->change($course, new CourseChange(null, null, false, null, false, null, false, null, false, null, false, null, null, rosterScope: RosterScope::NotCompleted));
        $this->assertInstanceOf(Course::class, $changed);
        $good = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->sole();
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->sole();
        [, $as] = $this->signedIn([...self::SEES_EVERY_FILTER, Permission::MembersMembershipView]);
        $made = [$good->public_id, $lapsed->public_id];
        $query = ['course' => $course->public_id];

        $reported = array_values(array_intersect($this->reported($as, $query), $made));
        $this->assertSame([$good->public_id], $reported, 'The member in good standing who has not completed it, and not the lapsed one.');
        $this->assertSame(array_values(array_intersect($this->listed($as, $query), $made)), $reported, 'The report keeps the course\'s people as the list does.');
    }

    public function test_a_run_given_a_course_its_completion_what_entry_requires_or_a_coming_registration_asks_what_each_asks_for_everyone(): void
    {
        [$course] = $this->classOfACourse();
        $asks = [
            'course' => [$course->public_id, Permission::MembersMembershipView],
            'courseCompleted' => ['true', Permission::CertificationsHoldingView],
            'holdsCertificationsToEnter' => ['true', Permission::CertificationsHoldingView],
            'hasComingRegistration' => ['true', Permission::EventsRegistrationViewAll],
        ];
        $every = [Permission::ReportsReportRun, Permission::ReportsPersonalDataExport, Permission::MembersPersonList, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::CertificationsHoldingView, Permission::EventsRegistrationViewAll];
        $report = $this->callOperation('GET', '/api/v1/reports/peopleList', null, $this->signedIn($every)[1])->assertStatus(200);
        $declared = array_column((array) $report->json('parameters'), 'requiredPermissions', 'name');

        foreach ($asks as $name => [$value, $permission]) {
            $this->assertContains($permission->value, $declared[$name], "{$name} asks {$permission->value}.");
            // A key holds exactly what it is given, so it can lack one permission of an area level a role gives whole.
            $without = KeysAlone::headers(KeysAlone::make($this->app, $this->people, array_values(array_filter($every, static fn (Permission $held): bool => $held !== $permission))));
            $parameters = $name === 'courseCompleted' ? ['course' => $course->public_id, $name => $value] : [$name => $value];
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
        $this->assertAnswersAsDeclared($report);
        $asked = array_column((array) $report->json('parameters'), 'requiredPermissions', 'name');
        $this->assertSame(['members.membership.view'], $asked['planId']);
        $this->assertSame(['money.paymentMethod.view'], $asked['savedMethod']);
        $this->assertSame(['members.person.view'], $asked['search']);
        $sorts = array_column((array) $report->json('sorts'), 'requiredPermissions', 'value');
        $this->assertSame(['displayName', '-displayName', 'legalName', '-legalName', 'createdAt', '-createdAt'], array_keys($sorts));
        $this->assertSame(['members.person.view'], $sorts['-displayName']);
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
        $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['sort' => 'colour'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    /**
     * A course that grants a certification of its own, free and asking no waiver, with a class of it two
     * days from now.
     *
     * @return array{0: Course, 1: Certification, 2: Event}
     */
    private function classOfACourse(): array
    {
        $ground = $this->app->make(SetUpForEvents::class);
        $events = $this->app->make(EventFixture::class);
        $facts = $ground->twoPriceCourse($events->money(0), $events->money(0), $events->money(0));
        $course = $this->app->make(Courses::class)->record($facts->id);
        $this->assertInstanceOf(Course::class, $course);
        DB::transaction(static function () use ($course): void {
            $course->waiver_asked = false;
            $course->save();
        });
        $certification = $this->app->make(Certifications::class)->create(new CertificationFacts('Report completion '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], $course, null, true));
        $class = $events->twoPriceClass($ground->area(), $ground->category(), $facts, CarbonImmutable::now()->addDays(2)->setTime(16, 0)->toDateTimeImmutable());

        return [$course, $certification, $class];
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
