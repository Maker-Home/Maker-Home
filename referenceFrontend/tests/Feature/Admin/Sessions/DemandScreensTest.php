<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Demand\DemandList;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\OperationPermission;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * Demand on the admin's side (docs/design.md EVT-17, EVT-18, EVT-20, EVT-41, REP-10, QUE-3), with
 * the client faked: each tab and the people interested in a program drawn with their rows and empty; a
 * program's row leading to its people, its offers and Schedule a class; the Demand tab on the list's bar (ADM-1): its
 * declaration, its two filters shown from the start and asked of the API, a task list's link drawing its
 * pill, the mend after the tab and role checks, and a refusal above the rows;
 * Close, Set program, Accept for a class and for a program with a double booking's second press, Decline,
 * and Accept and Decline of an instructor application, each as the call it sends; a refusal kept on its
 * form; each control drawn disabled for a person without its permission, the menu's entry among them;
 * the items of the four task lists with their words and where they lead; and the Demand card of a program's
 * page.
 */
final class DemandScreensTest extends SessionsScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** A request for the program. */
    private const string REQUEST = 'Requst01';

    /** A suggestion. */
    private const string SUGGESTION = 'Suggesti';

    /** An offer to teach the program. */
    private const string PROGRAM_OFFER = 'OfferOff';

    /** An offer to teach the class. */
    private const string CLASS_OFFER = 'Offeer02';

    /** An instructor application for the program. */
    private const string APPLICATION = 'Applicat';

    /** The class a new program offer's acceptance makes. */
    private const string MADE = 'Evennt09';

    /** Every permission the pages ask for. */
    private const array EVERY = [PermissionKey::EventsDemandView, PermissionKey::EventsProgramView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit,
        PermissionKey::EventsSessionRequestView, PermissionKey::EventsSessionRequestDelete, PermissionKey::EventsSessionRequestEdit, PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferAccept, PermissionKey::EventsTeachingOfferDecline,
        PermissionKey::EventsInstructorApplicationView, PermissionKey::EventsInstructorApplicationAccept, PermissionKey::EventsInstructorApplicationDecline];

    /**
     * A program's demand as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function demand(array $fields = []): array
    {
        return [
            'total' => 7, 'requestCount' => 5, 'expiringCount' => 3, 'weekdays' => ['monday' => 5], 'timesOfDay' => ['evening' => 5], 'waitlistCount' => 4,
            'recentSessionCount' => 3, 'recentSessionsWaiting' => 2, 'openOfferCount' => 1,
            'needsTeacher' => true, 'unmetDemand' => true, ...$fields,
        ];
    }

    /**
     * The program's last class, which started forty days ago.
     *
     * @return array<string, mixed>
     */
    private static function lastClass(): array
    {
        return ['id' => 'Evennt40', 'etag' => '"r0000000000000000000000000000ff40"', 'title' => 'Sample program', 'startsAt' => self::at('-40 days')];
    }

    /**
     * A request as listSessionRequests answers it: by default an open ask for the program, Monday and
     * Saturday evenings.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function asked(array $fields = []): array
    {
        return [
            'id' => self::REQUEST,
            'etag' => '"rd654420d2a3f4c628c5b7c103b3f5c38"', 'person' => A::personSummary('asker', 'Sample Asker'), 'program' => ['id' => self::PROGRAM, 'etag' => '"r55c5147669406a8534db06a27e0bc906"', 'name' => 'Sample program'],
            'suggestion' => null, 'weekdays' => ['saturday', 'monday'], 'timesOfDay' => ['evening'], 'status' => 'open', 'session' => null,
            'createdAt' => self::at('-3 days'), 'endedAt' => null, 'messageCount' => 0, ...$fields,
        ];
    }

    /**
     * An open suggestion that names an area.
     *
     * @param  int  $messages  How many messages its thread holds.
     * @return array<string, mixed>
     */
    private static function suggestionInArea(int $messages): array
    {
        return ['etag' => '"r8baee2a116bb98e18ee5640a5e1d4f55"', ...self::suggestion(), 'suggestion' => ['name' => 'Chair caning', 'description' => 'Weaving a seat.', 'area' => self::area(self::AREA, 'Wood shop')], 'messageCount' => $messages];
    }

    /**
     * An open suggestion that names no area.
     *
     * @return array<string, mixed>
     */
    private static function suggestion(): array
    {
        return self::asked(['id' => self::SUGGESTION, 'etag' => '"r71bc1106df04198ce118e742c47d8bb9"', 'program' => null, 'suggestion' => ['name' => 'Chair caning', 'description' => 'Weaving a seat.', 'area' => null], 'weekdays' => [], 'timesOfDay' => []]);
    }

    /**
     * An offer as listTeachingOffers answers it: by default an open offer to teach the program, with two
     * starts.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function offer(array $fields = []): array
    {
        return [
            'id' => self::PROGRAM_OFFER,
            'etag' => '"rfdbada9716467271f13aba74356ebc9a"', 'person' => A::personSummary('teacher', 'Sample Teacher'), 'program' => ['id' => self::PROGRAM, 'etag' => '"r55c5147669406a8534db06a27e0bc906"', 'name' => 'Sample program'],
            'session' => null, 'starts' => [self::at('+10 days'), self::at('+17 days')], 'note' => 'Evenings suit me.', 'status' => 'open',
            'createdAt' => self::at('-1 day'), 'endedAt' => null, ...$fields,
        ];
    }

    /**
     * An open offer to teach the class.
     *
     * @return array<string, mixed>
     */
    private static function classOffer(): array
    {
        return self::offer(['id' => self::CLASS_OFFER, 'session' => ['id' => self::EVENT, 'etag' => '"r5c141daad4a4c378e807588fe13f9e92"', 'title' => 'Safety class one', 'startsAt' => self::at('+2 days')], 'starts' => [], 'note' => null]);
    }

    /**
     * An instructor application as listInstructorApplications answers it: by default open, for the program.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function application(array $fields = []): array
    {
        return [
            'id' => self::APPLICATION,
            'etag' => '"r3410f8af538b913e14668a4ba7c3b873"', 'person' => A::personSummary('applicant', 'Sample Applicant'), 'program' => ['id' => self::PROGRAM, 'etag' => '"r55c5147669406a8534db06a27e0bc906"', 'name' => 'Sample program'],
            'note' => 'I run the lathe at home.', 'status' => 'open', 'createdAt' => self::at('-2 days'), 'endedAt' => null, ...$fields,
        ];
    }

    /**
     * A task list's item.
     *
     * @param  string  $taskList  Its task list.
     * @param  string  $type  The type of its record.
     * @param  string  $id  The record's id, which is the item's too.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function item(string $taskList, string $type, string $id, array $fields = []): array
    {
        return ['id' => $id, 'etag' => '"ree92976912a7a644cb84eccb07b391d5"', 'taskListKey' => $taskList, 'record' => ['type' => $type, 'id' => $id, 'etag' => '"ree92976912a7a644cb84eccb07b391d5"'], 'person' => null, 'since' => self::at('-1 day'), 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null,
            'notes' => [], 'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null, ...$fields];
    }

    public function test_the_demand_tab_draws_each_program_with_its_numbers_and_status_and_the_menu_offers_it(): void
    {
        $this->holding(...self::EVERY);
        $next = ['id' => self::EVENT, 'etag' => '"r5c141daad4a4c378e807588fe13f9e92"', 'title' => 'Safety class one', 'startsAt' => self::at('+2 days')];
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([
            ['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(['weekdays' => ['monday' => 1, 'saturday' => 4, 'sunday' => 3]]), 'lastSession' => self::lastClass(), 'nextSession' => $next],
            ['etag' => '"r832e36e3437ba910fa9ab2a0b25c6f7f"', ...self::program('ProgCo02', 'Quiet program'), 'needsMoreInstructors' => true,
                'demand' => self::demand(['requestCount' => 0, 'weekdays' => ['monday' => 0], 'timesOfDay' => ['evening' => 0], 'recentSessionCount' => 0, 'needsTeacher' => false, 'unmetDemand' => false])],
            ['etag' => '"r832e36e3437ba910fa9ab2a0b25c6f03"', ...self::program('ProgCo03', 'Open program'),
                'demand' => self::demand(['requestCount' => 2, 'weekdays' => array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], 2), 'timesOfDay' => ['morning' => 2, 'afternoon' => 2, 'evening' => 2], 'needsTeacher' => false, 'unmetDemand' => false])],
        ]));

        $page = $this->get('/admin/demand');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Demand');
        $page->assertSee('href="http://localhost/admin/demand"', false);
        $page->assertSeeInOrder(['Class', 'Interested', 'Days and times', 'Certifications expiring', 'Waitlist', 'Offers', 'Last taught', 'Next class', 'Status', 'Actions']);
        $page->assertDontSeeText('Recent classes');
        $page->assertSee('href="http://localhost/admin/programs/'.self::PROGRAM.'">Sample program</a>', false);
        $page->assertSeeTextInOrder(['Sample program', '5', 'Saturday 4, Sunday 3', 'Evening 5', '3', '4', '1', self::shown(self::at('-40 days')), 'Safety class one', 'Needs a teacher', 'Unmet demand', '2 of 3 recent classes had a waitlist', 'Schedule a class',
            'Quiet program', '0', 'Never', 'None', 'Schedule a class', 'Open program', 'Any day', 'Any time']);
        $page->assertDontSeeText('Needs more instructors');
        $page->assertSee('href="http://localhost/admin/demand/requests?programId='.self::PROGRAM.'&amp;status=open&amp;view=built-in-open" data-mh-target="tabStrip tabPanel" data-mh-tab="" data-testid="interested">5</a>', false);
        $page->assertSee('href="http://localhost/admin/demand/offers?programId='.self::PROGRAM.'&amp;status=open&amp;view=built-in-open" data-mh-target="tabStrip tabPanel" data-mh-tab="" data-testid="offers">1</a>', false);
        $page->assertSee('href="http://localhost/admin/sessions/new?program='.self::PROGRAM.'" data-testid="scheduleClass">Schedule a class</a>', false);
        $page->assertSee('href="http://localhost/admin/sessions/'.self::EVENT.'">Safety class one</a>', false);
        $page->assertSee('href="http://localhost/admin/demand/offers?status=open&amp;view=built-in-open"', false)->assertDontSee('href="http://localhost/admin/demand/requests"', false);
    }

    public function test_while_the_setting_is_off_the_demand_tab_and_a_programs_card_draw_no_expiring_certifications(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(['expiringCount' => 0])]]));
        $this->get('/admin/demand')->assertOk()->assertSeeInOrder(['Program', 'Interested', 'Waitlist'])->assertDontSeeText('expiring');

        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(['expiringCount' => 0])]);
        $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->assertSeeTextInOrder(['Interested', '5', 'Waitlist'])->assertDontSeeText('expiring');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/settings/demandCountsExpiring'), 'A person who may not read the settings is not sent to read one.');
    }

    public function test_while_the_setting_is_on_the_demand_tab_and_a_programs_card_draw_certifications_expiring_though_none_is(): void
    {
        $this->holding(...[...self::EVERY, PermissionKey::SystemSettingView]);
        $this->api->fallback('GET', '/api/v1/settings/demandCountsExpiring', 200, ['key' => 'demandCountsExpiring', 'etag' => '"r438075b6ed4960cba81ce8b07170a894"', 'secret' => false, 'isSet' => true, 'type' => 'boolean', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false,
            'value' => true, 'updatedAt' => A::MOMENT, 'default' => false]);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(['expiringCount' => 0])]]));
        $this->get('/admin/demand')->assertOk()->assertSeeInOrder(['Program', 'Interested', 'Certifications expiring', 'Waitlist']);

        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(['expiringCount' => 0])]);
        $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->assertSeeTextInOrder(['Interested', '5', 'Certifications expiring', '0', 'Waitlist']);
    }

    public function test_the_demand_tab_leaves_out_no_control_and_names_a_program_and_a_class_in_plain_words_where_their_pages_may_not_be_opened(): void
    {
        $next = ['id' => self::EVENT, 'etag' => '"r5c141daad4a4c378e807588fe13f9e92"', 'title' => 'Safety class one', 'startsAt' => self::at('+2 days')];
        $script = function () use ($next): void {
            $this->api->fallback('GET', '/api/v1/settings/demandCountsExpiring', 200, ['key' => 'demandCountsExpiring', 'etag' => '"r438075b6ed4960cba81ce8b07170a894"', 'secret' => false, 'isSet' => false, 'type' => 'boolean', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false,
                'value' => false, 'updatedAt' => null, 'default' => false]);
            $this->api->respond('GET', '/api/v1/programs', 200, A::list([['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(), 'nextSession' => $next]]));
        };
        $this->assertControlsDisabledNotLeftOut('/admin/demand', [PermissionKey::EventsDemandView], $script);
        $this->holding(PermissionKey::EventsDemandView, PermissionKey::EventsDemandMineView);
        $script();

        $page = $this->get('/admin/demand')->assertOk();

        $page->assertSeeText('Sample program')->assertSeeText('Safety class one');
        $page->assertDontSee('href="http://localhost/admin/programs/'.self::PROGRAM.'"', false)->assertDontSee('href="http://localhost/admin/sessions/'.self::EVENT.'"', false);
        foreach (['interested">5', 'offers">1', 'scheduleClass">Schedule a class'] as $control) {
            $page->assertSee('title="'.NoPermission::WORDS.'" data-testid="'.$control.'<span', false);
        }
        $page->assertDontSee('/admin/demand/requests?', false)->assertDontSee('/admin/sessions/new', false);
    }

    public function test_the_demand_tab_with_no_program_says_so(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        $this->get('/admin/demand')->assertOk()->assertSee('data-testid="noDemand"', false)->assertSeeText('No class has demand.')
            ->assertSee('href="http://localhost/admin/demand?show=all" data-mh-target="listBar listResults" data-testid="demandShowAll"', false);
        $this->get('/admin/demand?show=all')->assertOk()->assertSee('data-testid="noDemand"', false)->assertSeeText('No classes yet.')->assertDontSee('data-testid="demandShowAll"', false);
    }

    public function test_the_demand_tab_lists_classes_alone_opens_on_those_with_demand_and_show_all_asks_every_class(): void
    {
        $this->holding(...self::EVERY);
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand()]]));

        $opened = $this->get('/admin/demand')->assertOk()->assertSeeText('Classes with demand.');
        $opened->assertSee('href="http://localhost/admin/demand?show=all" data-mh-target="listBar listResults" data-testid="demandShowAll"', false);
        $this->get('/admin/demand?show=all')->assertOk()->assertDontSee('data-testid="demandShowAll"', false)->assertDontSeeText('Classes with demand.');

        $this->assertSame([['hasDemand' => 'true', 'type' => 'class', 'returnTotalSize' => 'true'], ['type' => 'class', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/programs'), 'query'));
    }

    public function test_needs_more_instructors_is_drawn_on_the_needs_a_teacher_view_alone(): void
    {
        $this->holding(...self::EVERY);
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([['etag' => '"r832e36e3437ba910fa9ab2a0b25c6f7f"', ...self::program('ProgCo02', 'Quiet program'), 'needsMoreInstructors' => true, 'demand' => self::demand()]]));

        $this->get('/admin/demand')->assertOk()->assertSeeText('Quiet program')->assertDontSeeText('Needs more instructors');
        $this->get('/admin/demand?needsTeacher=yes')->assertOk()->assertSeeText('Needs more instructors');
    }

    public function test_the_demand_tab_registers_its_lists_declaration_with_three_filters_from_the_start(): void
    {
        $list = app(ListRegistry::class)->named(DemandList::ROUTE, DemandList::OPERATION);

        $this->assertEquals(DemandList::declaration(), $list);
        $this->assertSame(['listPrograms', null, null, null, [], []], [$list->operation, $list->neighbors, $list->report, $list->search, $list->orders, $list->views]);
        $this->assertSame(
            [['needsTeacher', 'Needs a teacher', true, ['events.demand.view']], ['unmetDemand', 'Unmet demand', true, ['events.demand.view']], ['show', 'Show', true, ['events.demand.view']]],
            array_map(static fn (ListFilter $filter): array => [$filter->field, $filter->label, $filter->shown, array_map(static fn (PermissionKey|string $key): string => $key instanceof PermissionKey ? $key->value : OperationPermission::of($key), $filter->shownWith)], $list->filters),
        );
    }

    public function test_the_demand_tab_draws_its_filters_on_the_bar_from_the_start_and_asks_only_the_classes_with_demand(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        $html = (string) $this->get('/admin/demand')->assertOk()->getContent();

        $this->assertSame([['hasDemand' => 'true', 'type' => 'class', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/programs'), 'query'), 'Nothing but the classes with demand narrows the list that its address does not say.');
        foreach (['needsTeacher' => 'Needs a teacher', 'unmetDemand' => 'Unmet demand'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $html, $label.' is shown, not set.');
        }
        foreach (['data-testid="demandFilters"', 'data-testid="views"', 'data-testid="clearAll"'] as $none) {
            $this->assertStringNotContainsString($none, $html);
        }
        $this->assertLessThan(strpos($html, 'data-testid="listBar"'), strpos($html, 'aria-label="Demand"'), 'The head and its tabs stand over the bar.');
    }

    public function test_each_filter_of_the_demand_tab_is_asked_of_the_api_and_a_task_lists_link_draws_its_pill(): void
    {
        $this->holding(...self::EVERY);
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([], 'nextPrograms'));

        $teacher = (string) $this->get('/admin/demand?needsTeacher=yes')->assertOk()->assertSeeText('No results.')->getContent();
        $demand = (string) $this->get('/admin/demand?unmetDemand=yes')->assertOk()->getContent();
        $this->get('/admin/demand?unmetDemand=no')->assertOk();

        $this->assertSame([['needsTeacher' => 'true', 'hasDemand' => 'true', 'type' => 'class', 'returnTotalSize' => 'true', 'limit' => '50'], ['unmetDemand' => 'true', 'hasDemand' => 'true', 'type' => 'class', 'returnTotalSize' => 'true', 'limit' => '50'], ['unmetDemand' => 'false', 'hasDemand' => 'true', 'type' => 'class', 'returnTotalSize' => 'true', 'limit' => '50']], array_map(static fn (array $call): array => [...$call['query'], 'limit' => $call['query']['limit'] ?? '50'], $this->api->callsTo('GET', '/api/v1/programs')));
        $this->assertStringContainsString('>Needs a teacher: Yes<', $teacher);
        $this->assertStringContainsString('>Unmet demand: Yes<', $demand);
        $this->assertStringContainsString('href="http://localhost/admin/demand?needsTeacher=yes&amp;cursor=nextPrograms"', $teacher, 'The next page keeps the filter.');
        $this->assertStringContainsString('href="http://localhost/admin/demand" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $teacher);
    }

    public function test_the_tab_the_person_is_led_to_and_the_role_check_come_before_an_address_is_mended(): void
    {
        $this->holding(PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView);

        $this->get('/admin/demand?needsTeacher=maybe')->assertStatus(302)->assertRedirect('http://localhost/admin/demand/offers');
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->holding(...self::EVERY);

        $this->get('/admin/demand?needsTeacher=maybe&unmetDemand=yes&bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/demand?unmetDemand=yes');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/programs'), 'Nothing is read before the address is mended.');
    }

    public function test_a_refusal_of_the_programs_is_shown_above_the_rows_under_the_bar(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/programs', 400, A::refusal('invalidArgument', 'Check the filters.'));

        $page = $this->get('/admin/demand?needsTeacher=yes');

        $page->assertStatus(400);
        $html = (string) $page->getContent();
        $this->assertLessThan(strpos($html, 'Check the filters.'), strpos($html, 'data-testid="listBar"'));
        $page->assertDontSee('data-testid="noDemand"', false)->assertDontSee('data-testid="demandRow"', false);
    }

    public function test_the_people_interested_in_a_program_are_drawn_under_demand_with_its_days_and_times_and_schedule_a_class(): void
    {
        $this->holding(...[...self::EVERY, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView]);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(['weekdays' => ['monday' => 2, 'saturday' => 1]])]);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::asked(), array_diff_key(self::asked(['id' => 'Requst02', 'etag' => '"rfd4a6a10786506b62a479e146e26f289"', 'weekdays' => [], 'timesOfDay' => []]), ['person' => true])]));

        $page = $this->get('/admin/demand/requests?programId='.self::PROGRAM.'&status=open');

        self::assertAdminPage($page);
        $query = $this->api->callsTo('GET', '/api/v1/sessionRequests')[0]['query'];
        $this->assertSame(['programId' => self::PROGRAM, 'status' => 'open', 'suggestion' => 'false', 'returnTotalSize' => 'true'], $query);
        $page->assertSeeTextInOrder(['People interested in Sample program', 'All programs', 'Days', 'Monday 2, Tuesday 0, Wednesday 0, Thursday 0, Friday 0, Saturday 1, Sunday 0',
            'Times', 'Morning 0, Afternoon 0, Evening 5', 'Schedule a class', 'Person', 'Days', 'Times', 'Since',
            'Sample Asker', 'Monday, Saturday', 'Evening', self::shown(self::at('-3 days')), 'Close', 'Any day', 'Any time']);
        $page->assertDontSee('<th scope="col">Program</th>', false);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('asker').'">Sample Asker</a>', false);
        $page->assertSee('href="http://localhost/admin/sessions/new?program='.self::PROGRAM.'" data-testid="scheduleClass">Schedule a class</a>', false);
        $page->assertSee('href="http://localhost/admin/demand" data-mh-target="tabStrip tabPanel" data-mh-tab data-testid="allPrograms">All programs</a>', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="close"'));
        $this->assertMatchesRegularExpression('#<a href="http://localhost/admin/demand" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab\s+id="tab-admin-demand-index"\s+aria-current="page"\s*>Demand</a>#', (string) $page->getContent(), 'The strip keeps Demand marked.');
    }

    public function test_the_people_interested_with_no_program_lead_to_the_demand_tab(): void
    {
        $this->holding(...self::EVERY);

        $this->get('/admin/demand/requests')->assertRedirect('http://localhost/admin/demand');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessionRequests'));
    }

    public function test_the_requests_and_suggestions_tabs_with_none_open_say_so(): void
    {
        $this->holding(...self::EVERY);
        $this->api->fallback('GET', '/api/v1/sessionRequests', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(self::PROGRAM, 'Sample program'));

        $this->get('/admin/demand/requests?programId='.self::PROGRAM)->assertOk()->assertSeeText('Nobody is interested yet.');
        $this->get('/admin/demand/suggestions')->assertOk()->assertSeeText('No suggestions yet.');
    }

    public function test_the_suggestions_tab_draws_each_open_suggestion_with_set_program_and_close(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::suggestion()]));

        $page = $this->get('/admin/demand/suggestions');

        self::assertAdminPage($page);
        $this->assertSame('true', $this->api->callsTo('GET', '/api/v1/sessionRequests')[0]['query']['suggestion'] ?? null);
        $page->assertSeeTextInOrder(['Name', 'Description', 'Suggested by', 'Days', 'Times', 'Since', 'Chair caning', 'Weaving a seat.', 'Sample Asker', 'Any day', 'Any time']);
        $page->assertSee('href="http://localhost/admin/demand/suggestions/'.self::SUGGESTION.'/program"', false)->assertSee('data-testid="setProgram">Set program</a>', false);
        $page->assertSee('data-testid="close"', false);
    }

    public function test_a_suggestion_that_names_an_area_draws_it_with_message_the_steward_and_its_count(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::suggestionInArea(3)]));

        $page = $this->get('/admin/demand/suggestions');

        $page->assertSeeTextInOrder(['Area', 'Chair caning', 'Wood shop']);
        $page->assertSee('href="http://localhost/admin/demand/suggestions/'.self::SUGGESTION.'/messages"', false)->assertSeeText('Message the steward (3)');
    }

    public function test_set_program_sends_the_area_only_where_it_was_changed_and_no_area_as_none(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::suggestionInArea(0)]));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::program(self::PROGRAM, 'Sample program')]));
        $this->api->respond('GET', '/api/v1/sessionAreas', 200, A::list([self::area(self::AREA, 'Area one')]));

        $form = $this->get('/admin/demand/suggestions/'.self::SUGGESTION.'/program');
        $form->assertSeeTextInOrder(['Program', 'Area', 'No area', 'Area one'])->assertSee('name="areaWas" value="'.self::AREA.'"', false);

        $this->api->respond('PATCH', '/api/v1/sessionRequests/'.self::SUGGESTION, 200, ['etag' => '"rb0ccd53f7feb9659c4ae611b0e576182"', ...self::suggestionInArea(0), 'program' => ['id' => self::PROGRAM, 'etag' => '"r55c5147669406a8534db06a27e0bc906"', 'name' => 'Sample program']]);
        $this->patch('/admin/demand/suggestions/'.self::SUGGESTION.'/program', ['etag' => self::ROW_TAG, 'programId' => self::PROGRAM, 'areaId' => self::AREA, 'areaWas' => self::AREA]);
        $this->api->respond('PATCH', '/api/v1/sessionRequests/'.self::SUGGESTION, 200, ['etag' => '"rb0ccd53f7feb9659c4ae611b0e576182"', ...self::suggestionInArea(0), 'program' => ['id' => self::PROGRAM, 'etag' => '"r55c5147669406a8534db06a27e0bc906"', 'name' => 'Sample program']]);
        $this->patch('/admin/demand/suggestions/'.self::SUGGESTION.'/program', ['etag' => self::ROW_TAG, 'programId' => self::PROGRAM, 'areaId' => '', 'areaWas' => self::AREA]);

        $sent = $this->api->callsTo('PATCH', '/api/v1/sessionRequests/'.self::SUGGESTION);
        $this->assertSame(['programId' => self::PROGRAM], $sent[0]['body']);
        $this->assertSame(['programId' => self::PROGRAM, 'areaId' => null], $sent[1]['body']);
    }

    public function test_the_thread_of_a_suggestion_opens_for_its_stewards_and_send_writes_to_its_person(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::suggestionInArea(1)]));
        $this->api->respond('GET', '/api/v1/sessionRequests/'.self::SUGGESTION.'/messages', 200, A::list([
            ['id' => A::id('asked'), 'etag' => '"r9c1d2e3f4a5b6c7d8e9f0a1b2c3d4e5f"', 'sessionRequestId' => self::SUGGESTION, 'writtenBy' => A::personSummary('asker', 'Sample Asker'), 'writtenByIntegrationKey' => null, 'writtenAs' => 'member', 'text' => 'Could it use the bench room?', 'createdAt' => self::at('-1 hour')],
        ]));

        $page = $this->get('/admin/demand/suggestions/'.self::SUGGESTION.'/messages');

        self::assertAdminPage($page);
        $page->assertSeeTextInOrder(['Messages about Chair caning', 'With Sample Asker', 'Sample Asker', 'Could it use the bench room?', 'Your message', 'Send']);
        $this->api->respond('POST', '/api/v1/sessionRequests/'.self::SUGGESTION.'/messages', 201, ['id' => A::id('reply'), 'etag' => '"r9c1d2e3f4a5b6c7d8e9f0a1b2c3d4e60"', 'sessionRequestId' => self::SUGGESTION, 'writtenBy' => A::personSummary('signedIn', 'Sample Admin'), 'writtenByIntegrationKey' => null, 'writtenAs' => 'steward', 'text' => 'Yes, on Saturdays.', 'createdAt' => self::at('-1 minute')]);
        $this->post('/admin/demand/suggestions/'.self::SUGGESTION.'/messages', ['idempotencyKey' => str_repeat('m', 32), 'text' => 'Yes, on Saturdays.'])
            ->assertRedirect('http://localhost/admin/demand/suggestions/'.self::SUGGESTION.'/messages');
        $this->assertSame(['text' => 'Yes, on Saturdays.'], $this->api->callsTo('POST', '/api/v1/sessionRequests/'.self::SUGGESTION.'/messages')[0]['body']);
    }

    public function test_the_offers_tab_draws_each_open_offer_each_row_its_own_anchor(): void
    {
        $this->holding(...[...self::EVERY, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView]);
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([self::offer(), self::classOffer()]));

        $page = $this->get('/admin/demand/offers?status=open');

        self::assertAdminPage($page);
        $this->assertSame(['status' => 'open', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/teachingOffers')[0]['query']);
        $page->assertSee('id="offer-'.self::PROGRAM_OFFER.'"', false)->assertSee('id="offer-'.self::CLASS_OFFER.'"', false);
        $page->assertSeeTextInOrder(['Sample program', 'Sample Teacher', self::shown(self::at('+10 days')), self::shown(self::at('+17 days')), 'Evenings suit me.',
            'Safety class one', self::shown(self::at('+2 days')), 'Sample Teacher']);
        $page->assertSee('href="http://localhost/admin/demand/offers/'.self::PROGRAM_OFFER.'/accept"', false)->assertSee('data-testid="accept">Accept</a>', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'href="http://localhost/admin/people/'.A::id('teacher').'">Sample Teacher</a>'));
        $page->assertSee('action="http://localhost/admin/demand/offers/'.self::CLASS_OFFER.'/acceptance"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="decline"'));
    }

    public function test_the_bars_of_offers_applications_suggestions_and_the_people_interested_draw_their_filters_and_send_them(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([self::offer(['status' => 'accepted', 'endedAt' => self::at('-1 hour')])]));
        $this->api->fallback('GET', '/api/v1/instructorApplications', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessionRequests', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(self::PROGRAM, 'Sample program'));

        $offers = $this->get('/admin/demand/offers?sessionId='.self::EVENT.'&status=accepted')->assertOk();
        $open = (string) $this->get('/admin/demand/applications?status=open&view=built-in-open')->assertOk()->getContent();
        $suggestions = (string) $this->get('/admin/demand/suggestions?status=closed')->assertOk()->getContent();
        $people = (string) $this->get('/admin/demand/requests?programId='.self::PROGRAM.'&status=scheduled')->assertOk()->getContent();

        $this->assertSame(['sessionId' => self::EVENT, 'status' => 'accepted', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/teachingOffers')[0]['query']);
        $this->assertSame(['status' => 'closed', 'suggestion' => 'true', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/sessionRequests')[0]['query']);
        $this->assertSame(['programId' => self::PROGRAM, 'status' => 'scheduled', 'suggestion' => 'false', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/sessionRequests')[1]['query']);
        foreach (['programId' => 'Program', 'sessionId' => 'Class', 'status' => 'Status'] as $field => $label) {
            $offers->assertSee('data-testid="pill-'.$field.'"', false);
        }
        $offers->assertSee('>Status: Accepted<', false)->assertSee('data-testid="rowStatus">Accepted<', false)->assertDontSee('data-testid="decline"', false);
        $this->assertStringContainsString('View: Open', $open);
        $this->assertStringContainsString('>Status: Closed<', $suggestions);
        $this->assertStringContainsString('>Status: Scheduled<', $people);
        $this->assertStringNotContainsString('data-testid="pill-programId"', $people, 'The program a row or a page set has no pill.');
        $this->assertStringContainsString('href="http://localhost/admin/demand/requests?programId='.self::PROGRAM.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $people, 'Clear all keeps the program.');
    }

    public function test_the_offers_tab_with_none_open_says_so(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([]));

        $this->get('/admin/demand/offers')->assertOk()->assertSeeText('No offers yet.');
    }

    public function test_the_applications_tab_draws_each_open_application_each_row_its_own_anchor(): void
    {
        $this->holding(...[...self::EVERY, PermissionKey::MembersPersonView]);
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application()]));

        $page = $this->get('/admin/demand/applications?status=open');

        self::assertAdminPage($page);
        $this->assertSame(['status' => 'open', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/instructorApplications')[0]['query']);
        $page->assertSee('id="application-'.self::APPLICATION.'"', false);
        $page->assertSeeInOrder(['Program', 'Applicant', 'What they know', 'Applied', 'Actions',
            'href="http://localhost/admin/programs/'.self::PROGRAM.'">Sample program</a>', 'href="http://localhost/admin/people/'.A::id('applicant').'">Sample Applicant</a>',
            'I run the lathe at home.', self::shown(self::at('-2 days'))], false);
        $page->assertSee('action="http://localhost/admin/demand/applications/'.self::APPLICATION.'/acceptance"', false)
            ->assertSee('action="http://localhost/admin/demand/applications/'.self::APPLICATION.'/decline"', false);
        $page->assertSeeText('Sample Applicant becomes an instructor of Sample program.');
        $this->assertMatchesRegularExpression('#<a href="http://localhost/admin/demand/applications\?status=open&amp;view=built-in-open" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab\s+id="tab-admin-demand-applications"\s+aria-current="page"\s*>Applications</a>#', (string) $page->getContent());
    }

    public function test_the_applications_tab_with_none_open_says_so(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([]));

        $this->get('/admin/demand/applications')->assertOk()->assertSeeText('No applications yet.');
    }

    public function test_an_application_whose_person_the_server_leaves_out_names_no_one(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([array_diff_key(self::application(), ['person' => true])]));

        $page = $this->get('/admin/demand/applications')->assertOk();

        $page->assertSeeText('This person becomes an instructor of Sample program.')->assertDontSee('/admin/people/', false);
    }

    public function test_the_applications_tab_asks_for_the_program_named_and_its_bar_shows_it_set(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application()]));

        $page = $this->get('/admin/demand/applications?programId='.self::PROGRAM.'&status=open')->assertOk();

        $this->assertSame(['programId' => self::PROGRAM, 'status' => 'open', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/instructorApplications')[0]['query']);
        $page->assertDontSee('data-testid="everyProgram"', false)->assertSee('>Status: Open<', false);
        $this->assertMatchesRegularExpression('#data-testid="pill-programId".*?<summary class="btn mh-btn--soft mh-pill mh-pill--set"#s', (string) $page->getContent(), 'The program the address names is set on its pill.');
    }

    public function test_accept_of_an_application_sends_nothing_but_its_key_and_the_tab_says_who_now_teaches(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/accept', 200, self::application(['status' => 'accepted', 'endedAt' => self::at('now')]));

        $this->from('/admin/demand/applications')->post('/admin/demand/applications/'.self::APPLICATION.'/acceptance', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('e', 32)])
            ->assertRedirect('http://localhost/admin/demand/applications');

        $call = $this->api->callsTo('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/accept')[0];
        $this->assertNull($call['body']);
        $this->assertSame(str_repeat('e', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([]));
        $this->get('/admin/demand/applications')->assertOk()->assertDontSee('data-testid="done"', false);
    }

    public function test_accept_goes_with_the_applications_tag_and_a_change_since_is_drawn_with_the_row_keeping_the_tag_it_sent(): void
    {
        $this->holding(...self::EVERY);
        $drawn = '"r3410f8af538b913e14668a4ba7c3b873"';
        $tab = 'http://localhost/admin/demand/applications';
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application()]));
        $this->api->respond('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/accept', 412, self::refused('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application(['etag' => '"r0000000000000000000000000000beef"'])]));
        $accept = '#action="[^"]*/admin/demand/applications/'.self::APPLICATION.'/acceptance".*?name="etag" value="([^"]*)"#s';

        preg_match($accept, (string) $this->get($tab)->assertOk()->getContent(), $first);
        $this->from($tab)->post($tab.'/'.self::APPLICATION.'/acceptance', ['etag' => $drawn, 'idempotencyKey' => str_repeat('f', 32)])->assertRedirect($tab);
        $again = (string) $this->get($tab)->assertOk()->getContent();
        preg_match($accept, $again, $kept);

        $this->assertSame($drawn, html_entity_decode($first[1] ?? ''));
        $this->assertSame($drawn, $this->api->callsTo('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/accept')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $again);
        $this->assertSame($drawn, html_entity_decode($kept[1] ?? ''), 'The refused row keeps the tag it sent.');
    }

    public function test_a_refused_accept_of_an_application_is_shown_at_the_top_of_its_tab(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/accept', 409, self::refused('applicationEnded', 'This application was already answered.'));

        $this->from('/admin/demand/applications')->post('/admin/demand/applications/'.self::APPLICATION.'/acceptance', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('f', 32)])
            ->assertRedirect('http://localhost/admin/demand/applications');
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application()]));

        $this->get('/admin/demand/applications')->assertOk()->assertSee('data-testid="rowRefused"', false)->assertSeeText('This application was already answered.');
    }

    public function test_the_guards_refusal_of_an_accept_is_drawn_beside_the_applications_row_in_the_servers_words(): void
    {
        $this->holding(...self::EVERY);
        $words = 'You can\'t accept your own application: the program\'s instructor certification carries permissions. Another person who may grant it can.';
        $this->api->respond('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/accept', 422, self::refused('ownRecord', $words));

        $this->from('/admin/demand/applications')->post('/admin/demand/applications/'.self::APPLICATION.'/acceptance', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('h', 32)])
            ->assertRedirect('http://localhost/admin/demand/applications');
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application()]));

        $this->get('/admin/demand/applications')->assertOk()->assertSee('data-testid="rowRefused"', false)->assertSee($words)
            ->assertDontSee('<button type="button" class="btn btn-outline-secondary btn-sm" disabled', false);
    }

    public function test_decline_of_an_application_sends_the_reason_with_its_key_and_an_empty_reason_sends_nothing(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/decline', 200, self::application(['status' => 'declined', 'endedAt' => self::at('now')]));

        $this->from('/admin/demand/applications')->post('/admin/demand/applications/'.self::APPLICATION.'/decline', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('g', 32), 'reason' => ''])
            ->assertRedirect('http://localhost/admin/demand/applications');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/decline'));
        $this->from('/admin/demand/applications')->post('/admin/demand/applications/'.self::APPLICATION.'/decline', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('g', 32), 'reason' => 'We need a second year of practice.'])
            ->assertRedirect('http://localhost/admin/demand/applications');

        $call = $this->api->callsTo('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/decline')[0];
        $this->assertSame(['reason' => 'We need a second year of practice.'], $call['body']);
        $this->assertSame(str_repeat('g', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([]));
        $this->get('/admin/demand/applications')->assertOk()->assertDontSee('data-testid="done"', false);
    }

    public function test_without_the_permission_to_decide_applications_accept_and_decline_are_drawn_disabled(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/demand/applications?programId='.self::PROGRAM, [PermissionKey::EventsInstructorApplicationView], function (): void {
            $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application()]));
        });
        $this->holding(PermissionKey::EventsInstructorApplicationView, PermissionKey::EventsInstructorApplicationMineView);
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application()]));

        $page = $this->get('/admin/demand/applications')->assertOk();

        $page->assertSee('title="You do not have permission for this." data-testid="accept">Accept<span', false);
        $page->assertSee('title="You do not have permission for this." data-testid="decline">Decline<span', false);
        $page->assertDontSee('/acceptance"', false)->assertDontSee('/decline"', false);
    }

    public function test_without_the_permission_to_view_applications_their_tab_is_drawn_disabled(): void
    {
        $this->holding(PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView);
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([]));

        $this->get('/admin/demand/offers')->assertOk()
            ->assertSee('<a class="opacity-50" aria-disabled="true" title="You do not have permission for this.">Applications<span class="visually-hidden">', false)
            ->assertDontSee('href="http://localhost/admin/demand/applications?', false);
    }

    public function test_the_menu_entry_is_offered_to_a_person_who_may_view_the_demand_alone(): void
    {
        $this->holding(PermissionKey::EventsDemandView);
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([]));

        self::assertMenuOffers($this->get('/admin/demand')->assertOk(), 'Demand');
    }

    public function test_the_menu_entry_opens_on_the_applications_tab_for_a_person_who_may_view_applications_alone(): void
    {
        $this->holding(PermissionKey::EventsInstructorApplicationView, PermissionKey::EventsInstructorApplicationMineView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([]));

        $this->get('/admin')->assertOk()->assertSee('href="http://localhost/admin/demand"', false);
        $this->get('/admin/demand')->assertRedirect('http://localhost/admin/demand/applications');
    }

    public function test_an_item_of_the_task_list_of_instructor_applications_names_its_program_and_leads_to_its_row(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/taskLists/instructorApplications/tasks', 200, A::list([
            self::item('instructorApplications', 'instructorApplication', self::APPLICATION, ['person' => A::personSummary('applicant', 'Sample Applicant'), 'instructorApplication' => ['programName' => 'Sample program']]),
        ]));

        $this->get('/admin/task-lists/instructorApplications')->assertOk()->assertSeeInOrder(['Instructor applications', 'Sample Applicant',
            'data-testid="itemRegistration">Instructor application: Sample program</span>',
            'href="http://localhost/admin/demand/applications#application-'.self::APPLICATION.'" data-testid="itemLeadsTo">The application</a>'], false);
    }

    public function test_close_sends_the_reason_and_the_tab_says_so(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('DELETE', '/api/v1/sessionRequests/'.self::SUGGESTION, 200, ['etag' => '"r8baee2a116bb98e18ee5640a5e1d4f55"', ...self::suggestion(), 'status' => 'closed']);

        $this->from('/admin/demand/suggestions')->delete('/admin/demand/requests/'.self::SUGGESTION, ['etag' => self::ROW_TAG, 'reason' => 'We have no loom.', 'from' => 'suggestions'])
            ->assertRedirect('http://localhost/admin/demand/suggestions');

        $this->assertSame(['reason' => 'We have no loom.'], $this->api->callsTo('DELETE', '/api/v1/sessionRequests/'.self::SUGGESTION)[0]['query']);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([]));
        $this->get('/admin/demand/suggestions')->assertOk()->assertDontSee('data-testid="done"', false);
    }

    public function test_a_refused_close_is_shown_at_the_top_of_its_tab(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('DELETE', '/api/v1/sessionRequests/'.self::REQUEST, 404, self::refused('notFound', 'That request is not on record.'));

        $people = 'http://localhost/admin/demand/requests?programId='.self::PROGRAM;

        $this->from($people)->delete('/admin/demand/requests/'.self::REQUEST, ['etag' => self::ROW_TAG, 'reason' => 'Done.', 'from' => 'requests'])->assertRedirect($people);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::asked()]));
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(self::PROGRAM, 'Sample program'));

        $this->get($people)->assertOk()->assertSee('data-testid="rowRefused"', false)->assertSeeText('That request is not on record.');
    }

    public function test_set_program_offers_the_programs_and_sends_the_one_chosen(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::suggestion()]));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::program(self::PROGRAM, 'Sample program')]));
        $this->api->respond('PATCH', '/api/v1/sessionRequests/'.self::SUGGESTION, 200, ['etag' => '"r8baee2a116bb98e18ee5640a5e1d4f55"', ...self::suggestion(), 'program' => ['id' => self::PROGRAM, 'etag' => '"r55c5147669406a8534db06a27e0bc906"', 'name' => 'Sample program']]);

        $form = $this->get('/admin/demand/suggestions/'.self::SUGGESTION.'/program');
        self::assertAdminPage($form);
        $form->assertSeeTextInOrder(['Set program', 'Chair caning', 'Program', 'Sample program', 'Set program']);

        $this->from('/admin/demand/suggestions/'.self::SUGGESTION.'/program')->patch('/admin/demand/suggestions/'.self::SUGGESTION.'/program', ['etag' => self::ROW_TAG, 'programId' => self::PROGRAM])
            ->assertRedirect('http://localhost/admin/demand/suggestions');
        $this->assertSame(['programId' => self::PROGRAM], $this->api->callsTo('PATCH', '/api/v1/sessionRequests/'.self::SUGGESTION)[0]['body']);
    }

    public function test_a_refused_set_program_is_kept_on_its_form_in_the_servers_words(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('PATCH', '/api/v1/sessionRequests/'.self::SUGGESTION, 422, self::refused('unknownReference', 'That program is deleted. Choose another.', ['programId' => 'Choose another program.']));
        $form = '/admin/demand/suggestions/'.self::SUGGESTION.'/program';

        $this->from($form)->patch($form, ['etag' => self::ROW_TAG, 'programId' => self::PROGRAM])->assertRedirect('http://localhost'.$form);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::suggestion()]));
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([self::program(self::PROGRAM, 'Sample program')]));

        $page = $this->get($form)->assertOk();
        $page->assertSeeText('That program is deleted. Choose another.')->assertSeeText('Choose another program.');
        $page->assertSee('<option value="'.self::PROGRAM.'" selected>', false);
    }

    public function test_set_program_sends_the_tag_of_the_suggestions_row_and_a_change_made_since_is_drawn_on_its_form_with_the_suggestion_as_it_stands(): void
    {
        $this->holding(...self::EVERY);
        $drawn = self::suggestion();
        $form = '/admin/demand/suggestions/'.self::SUGGESTION.'/program';
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([$drawn]));
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([[...$drawn, 'etag' => '"r3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d3d"', 'suggestion' => ['name' => 'Chair caning and rushing', 'description' => 'Weaving a seat.', 'area' => null]]]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([self::program(self::PROGRAM, 'Sample program')]));
        $this->api->respond('PATCH', '/api/v1/sessionRequests/'.self::SUGGESTION, 412, self::refused('changedSinceRead', self::CHANGED_SINCE));

        $before = (string) $this->get($form)->assertOk()->getContent();
        $this->from($form)->patch($form, ['etag' => $drawn['etag'], 'programId' => self::PROGRAM])->assertRedirect('http://localhost'.$form);
        $after = (string) $this->get($form)->assertOk()->getContent();

        $hidden = '<input type="hidden" name="etag" value="'.e($drawn['etag']).'">';
        $this->assertStringContainsString($hidden, $before);
        $this->assertSame($drawn['etag'], $this->api->callsTo('PATCH', '/api/v1/sessionRequests/'.self::SUGGESTION)[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString(self::CHANGED_SINCE, $after);
        $this->assertStringContainsString($hidden, $after, 'The form keeps the tag it was sent with until the suggestion is opened again.');
        $this->assertStringContainsString('Chair caning and rushing', $after, 'The form is drawn from the suggestion as it stands.');
    }

    public function test_accept_for_a_class_sends_nothing_but_its_key_and_the_tab_says_so(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', '/api/v1/teachingOffers/'.self::CLASS_OFFER.'/accept', 200, ['etag' => '"r3442c5e84bf2a233de448acc3ba1263f"', ...self::classOffer(), 'status' => 'accepted']);

        $this->from('/admin/demand/offers')->post('/admin/demand/offers/'.self::CLASS_OFFER.'/acceptance', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('a', 32)])
            ->assertRedirect('http://localhost/admin/demand/offers');

        $call = $this->api->callsTo('POST', '/api/v1/teachingOffers/'.self::CLASS_OFFER.'/accept')[0];
        $this->assertSame([], $call['body']);
        $this->assertSame(str_repeat('a', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([]));
        $this->get('/admin/demand/offers')->assertOk()->assertDontSee('data-testid="done"', false);
    }

    public function test_accept_for_a_program_sends_the_start_the_end_and_the_area_and_leads_to_the_class_made(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(['weekdays' => ['monday' => 1, 'saturday' => 4, 'sunday' => 3]])]);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([self::offer()]));
        $this->api->respond('POST', '/api/v1/teachingOffers/'.self::PROGRAM_OFFER.'/accept', 200, ['etag' => '"r9a95218036f3ea58d0d6eeadbb39684d"', ...self::offer(), 'status' => 'accepted', 'session' => ['id' => self::MADE, 'etag' => '"r9bf8a2f8e8ca141fa16213e5e8fd9329"', 'title' => 'Sample program', 'startsAt' => self::at('+17 days')]]);
        $form = '/admin/demand/offers/'.self::PROGRAM_OFFER.'/accept';

        $page = $this->get($form);
        self::assertAdminPage($page);
        $page->assertSeeTextInOrder(['Accept the offer', 'Sample program, Sample Teacher', '5 people interested · Saturday 4, Sunday 3 · Evening 5', 'Start', self::shown(self::at('+10 days')), self::shown(self::at('+17 days')), 'Another start', 'End', 'Left empty, 2 hours after the start.', 'Areas', 'Choose an area', 'Area one', 'Left with no area, the class has no place yet.', 'Accept']);
        $chosen = (new \DateTimeImmutable(self::at('+17 days')))->format(\DateTimeInterface::ATOM);

        $this->from($form)->post('/admin/demand/offers/'.self::PROGRAM_OFFER.'/acceptance', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('b', 32), 'start' => $chosen, 'endsAt' => '', 'areas' => [['areaId' => self::AREA, 'startsAt' => '', 'endsAt' => '']]])
            ->assertRedirect('http://localhost/admin/sessions/'.self::MADE);

        $call = $this->api->callsTo('POST', '/api/v1/teachingOffers/'.self::PROGRAM_OFFER.'/accept')[0];
        $this->assertSame(['startsAt' => self::at('+17 days'), 'areas' => [['areaId' => self::AREA]]], $call['body']);
        $this->assertSame(str_repeat('b', 32), $call['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_double_booking_warns_in_the_servers_words_and_accept_anyway_allows_it(): void
    {
        $this->holding(...self::EVERY);
        $clash = 'Area one is held then by Open night, from 6:00 pm to 9:00 pm.';
        $acceptance = '/api/v1/teachingOffers/'.self::PROGRAM_OFFER.'/accept';
        $this->api->respond('POST', $acceptance, 409, self::refused('areaClash', $clash));
        $this->api->respond('POST', $acceptance, 200, ['etag' => '"r9a95218036f3ea58d0d6eeadbb39684d"', ...self::offer(), 'status' => 'accepted', 'session' => ['id' => self::MADE, 'etag' => '"r9bf8a2f8e8ca141fa16213e5e8fd9329"', 'title' => 'Sample program', 'startsAt' => self::at('+20 days')]]);
        $form = '/admin/demand/offers/'.self::PROGRAM_OFFER.'/accept';
        $typed = self::typed(self::at('+20 days'));
        $sent = ['etag' => self::TAG, 'idempotencyKey' => str_repeat('c', 32), 'start' => 'typed', 'startsAt' => $typed, 'endsAt' => self::typed(self::at('+20 days +3 hours')), 'areas' => [['areaId' => self::AREA, 'startsAt' => '', 'endsAt' => '']]];

        $this->from($form)->post('/admin/demand/offers/'.self::PROGRAM_OFFER.'/acceptance', $sent)->assertRedirect('http://localhost'.$form);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([self::offer()]));
        $page = $this->get($form)->assertOk();

        $page->assertSee('data-testid="doubleBooking"', false)->assertSeeText($clash)->assertSee('data-testid="acceptAnyway">Accept anyway</button>', false);
        $page->assertSee('value="'.$typed.'"', false);
        $this->from($form)->post('/admin/demand/offers/'.self::PROGRAM_OFFER.'/acceptance', ['etag' => self::TAG, ...$sent, 'allowDoubleBooking' => '1'])->assertRedirect('http://localhost/admin/sessions/'.self::MADE);
        $utc = static fn (string $typed): string => (new \DateTimeImmutable($typed, new \DateTimeZone(self::ZONE)))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $this->assertSame(['startsAt' => $utc($typed), 'endsAt' => $utc($sent['endsAt']), 'areas' => [['areaId' => self::AREA]], 'allowDoubleBooking' => true], $this->api->callsTo('POST', $acceptance)[1]['body']);
    }

    public function test_decline_sends_the_reason_with_its_key(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('POST', '/api/v1/teachingOffers/'.self::PROGRAM_OFFER.'/decline', 200, ['etag' => '"r9a95218036f3ea58d0d6eeadbb39684d"', ...self::offer(), 'status' => 'declined']);

        $this->from('/admin/demand/offers')->post('/admin/demand/offers/'.self::PROGRAM_OFFER.'/decline', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'The lab is closed then.'])
            ->assertRedirect('http://localhost/admin/demand/offers');

        $call = $this->api->callsTo('POST', '/api/v1/teachingOffers/'.self::PROGRAM_OFFER.'/decline')[0];
        $this->assertSame(['reason' => 'The lab is closed then.'], $call['body']);
        $this->assertSame(str_repeat('d', 32), $call['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_rows_press_acts_in_place_redrawing_its_tabs_list_with_a_refusal_at_its_top(): void
    {
        $this->holding(...self::EVERY);
        $offers = 'http://localhost/admin/demand/offers';
        $this->api->respond('POST', '/api/v1/teachingOffers/'.self::PROGRAM_OFFER.'/decline', 200, ['etag' => '"r9a95218036f3ea58d0d6eeadbb39684d"', ...self::offer(), 'status' => 'declined']);
        $this->call('POST', $offers.'/'.self::PROGRAM_OFFER.'/decline', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'Closed.'], [], [], InPlace::pressed('offersList', $offers))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $offers);
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([]));
        $html = (string) $this->get($offers, InPlace::read('offersList'))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="noOffers"', InPlace::part($html, 'offersList'));
        $this->assertStringNotContainsString('data-testid="done"', $html);

        $suggestions = 'http://localhost/admin/demand/suggestions';
        $this->api->respond('DELETE', '/api/v1/sessionRequests/'.self::SUGGESTION, 200, ['etag' => '"r8baee2a116bb98e18ee5640a5e1d4f55"', ...self::suggestion(), 'status' => 'closed']);
        $this->call('DELETE', 'http://localhost/admin/demand/requests/'.self::SUGGESTION, ['etag' => self::ROW_TAG, 'reason' => 'No loom.', 'from' => 'suggestions'], [], [], InPlace::pressed('sessionRequests', $suggestions))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $suggestions);

        $applications = 'http://localhost/admin/demand/applications';
        $this->api->respond('POST', '/api/v1/instructorApplications/'.self::APPLICATION.'/accept', 409, self::refused('applicationEnded', 'This application was already answered.'));
        $this->call('POST', $applications.'/'.self::APPLICATION.'/acceptance', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('f', 32)], [], [], InPlace::pressed('applicationsList', $applications))
            ->assertRedirect($applications);
        $this->api->respond('GET', '/api/v1/instructorApplications', 200, A::list([self::application()]));
        $list = InPlace::part((string) $this->get($applications, InPlace::read('applicationsList'))->assertOk()->getContent(), 'applicationsList');
        $this->assertStringContainsString('data-testid="rowRefused"', $list);
        $this->assertStringContainsString('This application was already answered.', $list);
        $this->assertStringContainsString('target="applicationsList"', str_replace('data-mh-', '', $list), 'Accept and Decline name the list.');
    }

    public function test_a_press_on_a_narrowed_list_comes_back_to_it_narrowed(): void
    {
        $this->holding(...self::EVERY);
        $narrowed = 'http://localhost/admin/demand/offers?programId='.A::id('program').'&cursor=next';
        $this->api->respond('POST', '/api/v1/teachingOffers/'.self::PROGRAM_OFFER.'/decline', 200, ['etag' => '"r9a95218036f3ea58d0d6eeadbb39684d"', ...self::offer(), 'status' => 'declined']);

        $this->call('POST', 'http://localhost/admin/demand/offers/'.self::PROGRAM_OFFER.'/decline', ['etag' => self::TAG, 'idempotencyKey' => str_repeat('d', 32), 'reason' => 'Closed.'], [], [], InPlace::pressed('offersList', $narrowed))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/demand/offers?'.http_build_query(['programId' => A::id('program'), 'cursor' => 'next']));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/teachingOffers/'.self::PROGRAM_OFFER.'/decline'));
    }

    public function test_without_the_permission_to_decide_offers_accept_and_decline_are_drawn_disabled(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/demand/offers', [PermissionKey::EventsTeachingOfferView], function (): void {
            $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([self::offer(), self::classOffer()]));
        });
        $this->holding(PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView, PermissionKey::EventsProgramView, PermissionKey::EventsProgramMineView);
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([self::offer(), self::classOffer()]));

        $page = $this->get('/admin/demand/offers')->assertOk();

        $html = (string) $page->getContent();
        $this->assertSame(2, substr_count($html, 'title="You do not have permission for this." data-testid="accept">Accept<span'));
        $this->assertSame(2, substr_count($html, 'title="You do not have permission for this." data-testid="decline">Decline<span'));
        $page->assertDontSee('/acceptance"', false)->assertDontSee('/accept"', false);
    }

    public function test_without_the_permission_to_manage_requests_close_and_set_program_are_drawn_disabled(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/demand/suggestions', [PermissionKey::EventsSessionRequestView], function (): void {
            $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::suggestion()]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/demand/requests?programId='.self::PROGRAM, [PermissionKey::EventsSessionRequestView], function (): void {
            $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::asked()]));
            $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand()]);
        });
        $this->holding(PermissionKey::EventsSessionRequestView, PermissionKey::EventsSessionRequestMineView);
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([self::suggestion()]));

        $page = $this->get('/admin/demand/suggestions')->assertOk();

        $page->assertSee('title="You do not have permission for this." data-testid="setProgram">Set program<span', false);
        $page->assertSee('title="You do not have permission for this." data-testid="close">Close<span', false);
        $page->assertDontSee('/program"', false)->assertDontSee('<details class="mh-confirm-action"', false);
    }

    public function test_on_the_viewers_own_suggestion_set_program_and_close_are_drawn_disabled_since_the_server_refuses_the_program_and_the_reason_to_its_person(): void
    {
        $this->holding(PermissionKey::EventsSessionRequestView);
        $own = ['id' => $this->personId, 'etag' => self::SAMPLE_TAG, 'name' => self::ACCOUNT_NAME];
        $this->api->respond('GET', '/api/v1/sessionRequests', 200, A::list([['etag' => '"r8baee2a116bb98e18ee5640a5e1d4f55"', ...self::suggestion(), 'person' => $own]]));

        $page = $this->get('/admin/demand/suggestions')->assertOk();

        $page->assertSee('title="You do not have permission for this." data-testid="setProgram">Set program<span', false);
        $page->assertSee('title="You do not have permission for this." data-testid="close">Close<span', false);
        $page->assertDontSee('/program"', false)->assertDontSee('<details class="mh-confirm-action"', false);
    }

    public function test_a_tab_the_person_may_not_open_is_drawn_disabled_and_the_page_opens_on_the_first_they_may(): void
    {
        $this->holding(PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView);
        $this->api->respond('GET', '/api/v1/teachingOffers', 200, A::list([]));

        $this->get('/admin/demand')->assertRedirect('http://localhost/admin/demand/offers');
        $page = $this->get('/admin/demand/offers')->assertOk();

        foreach (['Demand', 'Suggestions'] as $tab) {
            $page->assertSee('<a class="opacity-50" aria-disabled="true" title="You do not have permission for this.">'.$tab.'<span class="visually-hidden">', false);
        }
        $page->assertSee('href="http://localhost/admin/demand/offers?status=open&amp;view=built-in-open"', false);
        $page->assertDontSee('href="http://localhost/admin/demand/requests"', false);
    }

    public function test_the_menu_entry_is_drawn_disabled_for_a_person_who_may_open_no_tab(): void
    {
        $this->holding(PermissionKey::EventsSessionView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([]));

        $page = $this->get('/admin')->assertOk();

        $page->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Demand</span><span class="visually-hidden">, '.NoPermission::WORDS.'</span></span>', false);
        $page->assertDontSee('href="http://localhost/admin/demand"', false);
        $this->get('/admin/demand')->assertForbidden();
    }

    public function test_the_items_of_the_three_task_lists_name_their_program_or_class_and_lead_to_it(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/taskLists/demand/tasks', 200, A::list([self::item('demand', 'program', self::PROGRAM)]));
        $this->api->respond('GET', '/api/v1/taskLists/needsTeacher/tasks', 200, A::list([self::item('needsTeacher', 'program', self::PROGRAM), self::item('needsTeacher', 'event', self::EVENT)]));
        $this->api->respond('GET', '/api/v1/taskLists/teachingOffers/tasks', 200, A::list([
            self::item('teachingOffers', 'teachingOffer', self::PROGRAM_OFFER, ['person' => A::personSummary('teacher', 'Sample Teacher'), 'teachingOffer' => ['programName' => 'Sample program', 'sessionId' => null, 'sessionStartsAt' => null, 'startCount' => 2]]),
            self::item('teachingOffers', 'teachingOffer', self::CLASS_OFFER, ['person' => A::personSummary('teacher', 'Sample Teacher'), 'teachingOffer' => ['programName' => 'Sample program', 'sessionId' => self::EVENT, 'sessionStartsAt' => self::at('+2 days'), 'startCount' => null]]),
        ]));
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(self::PROGRAM, 'Sample program'));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::calendarEvent());
        $day = (new \DateTimeImmutable(self::at('+2 days')))->format('l, F j');

        $this->get('/admin/task-lists/demand')->assertOk()->assertSeeInOrder(['Programs with unmet demand',
            'href="http://localhost/admin/demand?unmetDemand=yes" data-testid="itemLeadsTo">A program with unmet demand</a>', 'data-testid="itemRegistration">Sample program</span>'], false);
        $this->get('/admin/task-lists/needsTeacher')->assertOk()->assertSeeInOrder([
            'href="http://localhost/admin/demand?needsTeacher=yes" data-testid="itemLeadsTo">A program that needs a teacher</a>', 'data-testid="itemRegistration">Sample program</span>',
            'href="http://localhost/admin/sessions/'.self::EVENT.'" data-testid="itemLeadsTo">A session that needs a teacher</a>',
            'data-testid="itemRegistration">Safety class one, '.$day.'.</span>'], false);
        $this->get('/admin/task-lists/teachingOffers')->assertOk()->assertSeeInOrder(['Offers to teach', 'Sample Teacher',
            'data-testid="itemRegistration">Offer to teach: Sample program</span>', 'href="http://localhost/admin/demand/offers#offer-'.self::PROGRAM_OFFER.'" data-testid="itemLeadsTo">The offer</a>',
            'data-testid="itemRegistration">Offer to teach: Safety class one, '.$day.'</span>', 'href="http://localhost/admin/demand/offers#offer-'.self::CLASS_OFFER.'" data-testid="itemLeadsTo">The offer</a>'], false);
    }

    public function test_the_home_names_each_task_list_of_class_demand(): void
    {
        $this->holding(...self::EVERY);
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list([
            ['key' => 'demand', 'etag' => '"r655299800b717a997bfc807a385226c0"', 'count' => 2, 'oldestSince' => null, 'resolvable' => false, 'yours' => true], ['key' => 'needsTeacher', 'etag' => '"rbc9344361fc476149a449f2a8e52b1ce"', 'count' => 1, 'oldestSince' => null, 'resolvable' => false, 'yours' => true], ['key' => 'teachingOffers', 'etag' => '"r4a3b301d43049cee51b2393f63391768"', 'count' => 3, 'oldestSince' => null, 'resolvable' => false, 'yours' => true],
        ]));

        $page = $this->get('/admin')->assertOk();

        $page->assertSeeTextInOrder(['Programs with unmet demand', 'Needs a teacher', 'Offers to teach']);
        $page->assertSee('href="http://localhost/admin/task-lists/teachingOffers"', false);
    }

    public function test_a_programs_page_shows_its_demand_and_its_interested_fact_leads_to_its_people(): void
    {
        $this->holding(PermissionKey::EventsProgramView, PermissionKey::EventsProgramMineView, PermissionKey::EventsDemandView, PermissionKey::EventsDemandMineView, PermissionKey::EventsSessionRequestView, PermissionKey::EventsSessionRequestMineView);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'demand' => self::demand(['openOfferCount' => 2]), 'lastSession' => self::lastClass()]);

        $page = $this->get('/admin/programs/'.self::PROGRAM);

        self::assertAdminPage($page);
        $page->assertSee('data-testid="programDemand"', false);
        $page->assertSeeTextInOrder(['Demand', 'Interested', '5', 'Certifications expiring', '3', 'Waitlist', '4', 'Recent sessions', '2 of 3 had a waitlist', 'Last taught', self::shown(self::at('-40 days')),
            'Status', 'Needs a teacher, Unmet demand']);
        $page->assertSee('<dd class="mh-fact__value" data-testid="demandRequests"><a href="http://localhost/admin/demand/requests?programId='.self::PROGRAM.'&amp;status=open&amp;view=built-in-open">5</a></dd>', false);
        $page->assertDontSeeText('people interested');
        $page->assertSeeText('2 open offers to teach')->assertDontSee('href="http://localhost/admin/demand/offers?programId=', false);
    }

    public function test_a_retired_programs_page_still_draws_its_demand(): void
    {
        $this->holding(PermissionKey::EventsProgramView, PermissionKey::EventsProgramMineView, PermissionKey::EventsDemandView, PermissionKey::EventsDemandMineView, PermissionKey::EventsSessionRequestView, PermissionKey::EventsSessionRequestMineView);
        $this->api->respond('GET', '/api/v1/programs/'.self::PROGRAM, 200, ['etag' => '"rfc998e1e5d19dd79ae6da556e9002fa8"', ...self::program(self::PROGRAM, 'Sample program'), 'retiredAt' => self::at('-1 day'), 'demand' => self::demand()]);

        $this->get('/admin/programs/'.self::PROGRAM)->assertOk()->assertSee('data-testid="programDemand"', false)
            ->assertSee('href="http://localhost/admin/demand/requests?programId='.self::PROGRAM.'&amp;status=open&amp;view=built-in-open">5</a>', false);
    }
}
