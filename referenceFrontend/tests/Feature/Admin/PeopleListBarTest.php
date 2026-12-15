<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Lists\ShowListChoices;
use App\Http\Controllers\Admin\People\PeopleList;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PricingLevelAnswers;

/**
 * The bar over the list of people, drawn from what the list declares, and stepping from a person's page
 * through the list it was opened from (docs/design.md ADM-1, API-5, SEC-10, R559): the filters shown from
 * the start and under Add filter, each a part of the bar's one form sent by its one Apply, Remove filter,
 * Clear all, Sort, the built-in views, each control on a field the caller is not shown drawn disabled and
 * sending nothing, an address the reader mends answered with a redirect, a row's link
 * carrying the list's address, the person's page asking the neighbors with the same filters and order and
 * drawing Back first in the group beside Previous and Next, and a page opened another way, or with a
 * carried address that fails a check, drawing Back alone, to the other page of the admin screens the
 * address names where it names one. Registered for program, Completed program, Did not
 * complete program and Registered for a coming class each stand alone and send their field, the programs
 * read once for the three, the server's
 * refusal of a program is drawn in place of the list, and the neighbors are asked with them.
 */
final class PeopleListBarTest extends AdminTestCase
{
    private const string PEOPLE = '/api/v1/people';

    private const string LIST = 'http://localhost/admin/people';

    /** Every permission that shows a field of the list. */
    private const array SEES_ALL = [
        PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView,
        PermissionKey::MembersPlanView, PermissionKey::MoneyPaymentMethodView,
    ];

    /** The permissions that list programs, show whether one was completed and show coming registrations. */
    private const array SEES_PROGRAMS = [
        PermissionKey::EventsProgramView, PermissionKey::CertificationsCertificationHoldingView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsSessionWaitlistEntryView,
    ];

    private const string PROGRAM = 'ProgramProgramProgramCou01';

    private const string PROGRAM_TWO = 'ProgramProgramProgramCou02';

    public function test_the_people_screen_registers_its_lists_declaration(): void
    {
        $this->assertEquals(PeopleList::declaration(), app(ListRegistry::class)->named('admin.people.index', 'listPeople'));
    }

    public function test_the_bar_is_one_form_sent_by_one_apply_with_no_find_and_no_apply_in_a_pill(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $page = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertSame(['returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[0]['query'], 'Nothing narrows the list that its address does not say.');
        $bar = self::part($page, 'bar');
        $this->assertSame(1, substr_count($bar, '<form method="get"'), 'The filters, the search and the sort are one form.');
        $this->assertSame(1, substr_count($bar, '<button type="submit" class="btn btn-primary" data-mh-tour-target="barApply" data-testid="apply">Apply</button>'));
        $this->assertSame(1, substr_count($bar, '>Apply<'), 'No pill has an Apply of its own.');
        $this->assertStringNotContainsString('Find', $bar);
        $this->assertMatchesRegularExpression('#<input type="search" class="form-control" id="bar-search" name="search" value="" placeholder="Name or email"#', $bar, 'The search is a field of the form, with no button of its own.');
        $this->assertStringContainsString('<label class="visually-hidden" for="bar-search">Name or email</label>', $bar);
        $form = self::between($bar, '<form method="get"', '</form>');
        foreach (['pill-status', 'pill-planId', 'pill-suspended', 'pill-hasSignIn', 'sort', 'addFilter', 'listSearch'] as $part) {
            $this->assertStringContainsString('data-testid="'.$part.'"', $form, $part.' is in the form.');
        }
        $this->assertStringNotContainsString('data-testid="views"', $form, 'Views stands outside the form, as its rows hold forms of their own.');
        $this->assertLessThan(strpos($bar, 'data-testid="addFilter"'), strpos($bar, 'data-testid="pill-hasSignIn"'), 'The pills, then Add filter, then Apply, then Sort.');
        $this->assertLessThan(strpos($bar, 'data-testid="apply"'), strpos($bar, 'data-testid="addFilter"'));
        $this->assertLessThan(strpos($bar, 'data-testid="sort"'), strpos($bar, 'data-testid="apply"'));
        $this->assertStringNotContainsString('data-testid="sort"', self::between($bar, 'data-mh-pills>', 'data-testid="apply"'), 'Sort is not among the filters.');
        $this->assertMatchesRegularExpression('#data-mh-tour-target="barApply" data-testid="apply">Apply</button>\s*<details class="dropdown mh-dropdown" data-testid="sort" data-mh-tour-target="barSort" data-mh-pill data-field="sort" data-label="Sort">\s*<summary class="btn mh-btn--soft">Sort<#', $form, 'Sort stands just after Apply, inside the form, in the secondary color.');
        $this->assertStringNotContainsString('data-testid="clearAll"', $page);
        $this->assertStringContainsString('<script src="/assets/listBar.js?v=', $page);
    }

    public function test_each_pill_shown_from_the_start_is_a_menu_of_radios_any_first(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $page = (string) $this->get('/admin/people?status=lapsed&planId=PlanPlanPlanPlanPlan01')->assertOk()->getContent();

        foreach (['suspended' => 'Suspended', 'hasSignIn' => 'Can sign in'] as $field => $label) {
            $this->assertMatchesRegularExpression('#<summary class="btn mh-btn--soft mh-pill">'.$label.'<#', self::menu($page, 'pill-'.$field), $label.' is shown, not set, reading its label alone.');
        }
        $standing = self::menu($page, 'pill-status');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft mh-pill mh-pill--set" aria-current="true">Status: Lapsed', $standing);
        $this->assertMatchesRegularExpression('#name="status" value=""\s*>\s*<span>Any</span>.*name="status" value="good"\s*>\s*<span>Good standing</span>#s', $standing, 'Any first.');
        $this->assertMatchesRegularExpression('#name="status" value="lapsed"\s*checked>#', $standing);
        $this->assertStringNotContainsString('href=', $standing, 'A choice is a radio of the form, not a link.');
        $this->assertStringNotContainsString('Remove filter', $standing, 'A filter shown from the start is not removed.');
        $this->assertStringContainsString('>Plan: Sample plan', self::menu($page, 'pill-planId'), 'A record reads by its name.');
        $this->assertMatchesRegularExpression('#name="planId" value="PlanPlanPlanPlanPlan01"\s*checked>#', self::menu($page, 'pill-planId'));
    }

    public function test_add_filter_holds_the_filters_not_shown_with_their_own_fields_and_a_set_one_is_a_pill_with_remove_filter(): void
    {
        $this->holding(...[...self::SEES_ALL, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsSessionWaitlistEntryView]);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $plain = (string) $this->get('/admin/people')->assertOk()->getContent();
        $set = (string) $this->get('/admin/people?search=ada&suspended=no&hasComingRegistration=yes&sort=displayName')->assertOk()->getContent();

        $more = self::menu($plain, 'addFilter');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft mh-pill mh-pill--add">Add filter', $more);
        foreach (['hasComingRegistration' => 'Registered for a coming class', 'savedMethod' => 'Saved payment method'] as $field => $label) {
            $group = self::between($more, 'data-testid="more-'.$field.'"', '</div>'."\n".'                                            </div>');
            $this->assertStringContainsString('data-mh-add-pick hidden>'.$label.'</button>', $group, 'With script a pick shows the pill.');
            $this->assertStringContainsString('<div class="dropdown-header" data-mh-add-heading>'.$label.'</div>', $group);
            $this->assertMatchesRegularExpression('#name="'.$field.'" value=""\s*checked>#', $group, 'With script off the filter is set here and sent by Apply.');
            $this->assertStringContainsString('data-mh-bar-remove hidden>Remove filter</button>', $group);
        }
        $this->assertSame(['search' => 'ada', 'suspended' => 'false', 'sort' => 'displayName', 'hasComingRegistration' => 'true', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[1]['query']);
        $coming = self::menu($set, 'pill-hasComingRegistration');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft mh-pill mh-pill--set" aria-current="true">Registered for a coming class: Yes', $coming);
        $this->assertStringContainsString('<a class="btn btn-link btn-sm text-danger mh-bar__remove" href="'.self::LIST.'?search=ada&amp;suspended=no&amp;sort=displayName" data-mh-bar-remove>Remove filter</a>', $coming, 'Without script, Remove filter is the address without it.');
        $this->assertStringNotContainsString('more-hasComingRegistration', $set);
        $this->assertStringContainsString('more-savedMethod', self::menu($set, 'addFilter'));
    }

    public function test_the_saved_payment_method_filter_offers_its_three_choices_and_sends_the_one_chosen(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $more = self::menu((string) $this->get('/admin/people')->assertOk()->getContent(), 'addFilter');
        $this->get('/admin/people?savedMethod=notOfferedAtCheckout')->assertOk();

        $group = self::between($more, 'data-testid="more-savedMethod"', '</div>'."\n".'                                            </div>');
        preg_match_all('#name="savedMethod" value="([^"]*)"\s*>\s*<span>([^<]*)</span>#', $group, $choices);
        $this->assertSame(['none', 'chargeable', 'notOfferedAtCheckout'], $choices[1]);
        $this->assertSame(['None that can be charged', 'Can be charged', 'At a company not offered at checkout'], $choices[2]);
        $this->assertSame(['savedMethod' => 'notOfferedAtCheckout', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[1]['query']);
    }

    public function test_clear_all_clears_every_filter_the_search_and_the_view_and_keeps_the_order(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $page = (string) $this->get('/admin/people?search=ada&status=lapsed&sort=displayName&view=built-in-lapsed')->assertOk()->getContent();
        $sortedOnly = (string) $this->get('/admin/people?sort=displayName')->assertOk()->getContent();
        $searched = (string) $this->get('/admin/people?search=ada')->assertOk()->getContent();

        $this->assertStringContainsString('<a class="btn btn-link mh-bar__clear" href="'.self::LIST.'?sort=displayName" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll">Clear all</a>', $page);
        $this->assertStringContainsString('href="'.self::LIST.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $searched);
        $this->assertStringNotContainsString('data-testid="clearAll"', $sortedOnly, 'An order alone is kept by Clear all, so there is nothing to clear.');
        $this->assertStringNotContainsString('Clear filters', $page);
    }

    public function test_a_built_in_view_keeps_its_name_after_a_change_and_apply(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $page = (string) $this->get('/admin/people?status=lapsed&sort=displayName&view=built-in-lapsed')->assertOk()->getContent();

        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Lapsed<', self::views($page));
        $this->assertSame(1, substr_count(self::views($page), 'aria-current="true"'));
        $this->assertStringContainsString('<input type="hidden" name="view" value="built-in-lapsed">', self::between((string) strstr($page, 'data-testid="listBar"'), '<form method="get"', '</form>'), 'The form carries the built-in view on.');
        $this->assertSame(['status' => 'lapsed', 'sort' => 'displayName', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $this->get('/admin/people?status=lapsed&view=built-in-nothing')->assertStatus(303)->assertRedirect(self::LIST.'?status=lapsed');
    }

    public function test_a_filter_an_order_and_a_view_on_a_field_the_caller_is_not_shown_are_drawn_disabled_and_send_nothing(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $words = NoPermission::WORDS;

        $page = (string) $this->get('/admin/people')->assertOk()->getContent();

        foreach (['status' => 'Status', 'planId' => 'Plan', 'suspended' => 'Suspended', 'hasSignIn' => 'Can sign in'] as $field => $label) {
            $this->assertMatchesRegularExpression('#<button type="button" class="mh-pill mh-pill--disabled" disabled title="'.$words.'" data-testid="pill-'.$field.'"[^>]*>'.$label.'<span class="visually-hidden">, '.$words.'</span></button>#', $page, $label.' is drawn disabled where it stands.');
        }
        foreach (['savedMethod' => 'Saved payment method', 'hasComingRegistration' => 'Registered for a coming class'] as $field => $label) {
            $this->assertStringContainsString('disabled title="'.$words.'" data-testid="more-'.$field.'">'.$label.'<span class="visually-hidden">,</span> <span class="mh-dropdown__words">'.$words.'</span></button>', self::menu($page, 'addFilter'), $label.' is drawn disabled under Add filter.');
        }
        $this->assertStringNotContainsString('data-testid="listSearchDisabled"', $page, 'The search asks nothing beyond the list, so it is offered.');
        $this->assertSame(4, substr_count(self::menu($page, 'sort'), '<input type="radio" class="form-check-input" disabled>'), 'Each order on a field the caller is not shown is drawn disabled; the display name\'s two ask nothing beyond the list.');
        $this->assertSame(5, substr_count(self::views($page), 'disabled title="'.$words.'" data-testid="builtInViewDisabled"'), 'Each built-in view is drawn disabled.');
        $this->assertDoesNotMatchRegularExpression('#name="(standing|planId|suspended|hasSignIn|savedMethod|hasComingRegistration)"|name="sort" value="(legalName|-legalName|createdAt|-createdAt)"#', self::between($page, 'data-testid="listForm"', '</form>'), 'A disabled control belongs to no field of the form.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'), 'The choices of a disabled filter are not read.');
        $this->assertSame([['returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PEOPLE), 'query'));
    }

    public function test_an_address_that_carries_a_filter_the_caller_may_not_use_is_redirected_without_it(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView);

        $this->get('/admin/people?search=ada&status=lapsed&sort=-legalName')->assertStatus(303)->assertRedirect(self::LIST.'?search=ada&sort=-legalName');
        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE));
    }

    public function test_the_list_opens_with_the_frame_its_views_and_its_page_and_reads_the_plans_only_to_name_one_its_address_sets(): void
    {
        $this->holding(...self::SEES_ALL, ...self::SEES_PROGRAMS);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $this->get('/admin/people')->assertOk();
        $plain = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls);
        $this->api->calls = [];
        $this->get('/admin/people?planId='.self::OTHER)->assertOk();

        // Beside these the tour reads the app data where the session has a client of its own, which a test's does not.
        $this->assertSame(['GET /api/v1/tokens/current', 'GET /api/v1/organization', 'GET /api/v1/savedViews', 'GET '.self::PEOPLE], $plain, 'No choice of a filter is read when the list opens.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/plans'), 'The plans are read to name the one the address sets.');
    }

    public function test_a_record_filters_choices_are_fetched_from_a_page_that_names_each_as_a_link_that_sets_it(): void
    {
        $this->holding(...self::SEES_ALL, ...self::SEES_PROGRAMS);
        $this->api->always('GET', '/api/v1/programs', 200, self::page([self::program(self::PROGRAM, 'Program one')]));

        $page = $this->get('/admin/listViews/choices?from='.rawurlencode('/admin/people').'&field=completedProgramId')->assertOk();

        $page->assertSee('data-mh-choice data-field="completedProgramId" data-value="'.self::PROGRAM.'" data-testid="listChoice">Program one</a>', false);
        $page->assertSee('href="'.e(url('/admin/people').'?completedProgramId='.self::PROGRAM).'"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/programs'), 'The choices are read once a request, by the filter\'s own reader.');
        $this->getJson('/admin/listViews/choices?from='.rawurlencode('/admin/people').'&field=completedProgramId')->assertOk()
            ->assertExactJson(['field' => 'completedProgramId', 'choices' => [['value' => self::PROGRAM, 'name' => 'Program one']]])->assertHeader('Cache-Control', 'no-store, private');
        $this->get('/admin/listViews/choices?from='.rawurlencode('/admin/people').'&field=notAFilter')->assertNotFound();
    }

    public function test_the_choices_page_names_none_to_a_person_who_may_not_list_the_records_and_no_list_for_a_filter_that_is_not_a_records(): void
    {
        $this->holding(...[...self::SEES_ALL, PermissionKey::CertificationsCertificationHoldingView]);
        $this->api->always('GET', '/api/v1/programs', 200, self::page([self::program(self::PROGRAM, 'Program one')]));

        $page = $this->get('/admin/listViews/choices?from='.rawurlencode('/admin/people').'&field=completedProgramId')->assertOk();
        $notRecord = $this->get('/admin/listViews/choices?from='.rawurlencode('/admin/people').'&field=standing');

        $page->assertSee(ShowListChoices::NONE)->assertDontSee('Program one');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/programs'), 'A person who may not list the programs asks for none.');
        $notRecord->assertNotFound();
    }

    public function test_the_three_program_filters_ask_for_the_programs_once_for_a_page(): void
    {
        $this->holding(...self::SEES_ALL, ...self::SEES_PROGRAMS);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));
        $this->api->always('GET', '/api/v1/programs', 200, self::page([self::program(self::PROGRAM, 'Program one')]));

        $page = (string) $this->get('/admin/people?completedProgramId='.self::PROGRAM)->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/programs'), 'Registered for program, Completed program and Did not complete program share one read of the programs.');
        foreach (['registeredForProgramId', 'notCompletedProgramId'] as $field) {
            $this->assertMatchesRegularExpression('#name="'.$field.'" value="'.self::PROGRAM.'"\s*>\s*<span>Program one</span>#', $page, "{$field} still offers the programs.");
        }
        $this->assertStringContainsString('>Completed program: Program one', self::menu($page, 'pill-completedProgramId'));
    }

    public function test_add_filter_holds_registered_for_program_completed_program_did_not_complete_program_and_registered_for_a_coming_class_and_apply_sends_each(): void
    {
        $this->holding(...self::SEES_ALL, ...self::SEES_PROGRAMS);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));
        $this->api->always('GET', '/api/v1/programs', 200, self::page([self::program(self::PROGRAM, 'Program one'), self::program(self::PROGRAM_TWO, 'Program two')]));

        $plain = (string) $this->get('/admin/people')->assertOk()->getContent();
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/programs'), 'The programs are read only where the address sets a program.');
        $chosen = (string) $this->get('/admin/people?completedProgramId='.self::PROGRAM_TWO)->assertOk()->getContent();
        $this->get('/admin/people?registeredForProgramId='.self::PROGRAM.'&completedProgramId='.self::PROGRAM_TWO.'&notCompletedProgramId='.self::PROGRAM.'&hasComingRegistration=yes')->assertOk();

        $more = self::menu($plain, 'addFilter');
        foreach (['registeredForProgramId' => 'Registered for program', 'completedProgramId' => 'Completed program', 'notCompletedProgramId' => 'Did not complete program'] as $field => $label) {
            $program = self::between($more, 'data-testid="more-'.$field.'"', '</div>'."\n".'                                            </div>');
            $this->assertStringContainsString('data-mh-add-pick hidden>'.$label.'</button>', $program);
            $this->assertMatchesRegularExpression('#name="'.$field.'" value=""\s*checked>\s*<span>Any</span>#', $program, "{$label} offers Any.");
            $this->assertStringContainsString('data-testid="showChoices-'.$field.'"', $program, "{$label} fetches the programs when it is opened.");
            $this->assertStringNotContainsString('Program one', $program);
        }
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/programs')[0]['query']);
        $this->assertStringContainsString('data-mh-add-pick hidden>Registered for a coming class</button>', self::between($more, 'data-testid="more-hasComingRegistration"', '</div>'."\n".'                                            </div>'));
        $this->assertStringContainsString('>Completed program: Program two', self::menu($chosen, 'pill-completedProgramId'), 'Completed program stands alone.');
        $this->assertSame([['returnTotalSize' => 'true'], ['completedProgramId' => self::PROGRAM_TWO, 'returnTotalSize' => 'true'], ['registeredForProgramId' => self::PROGRAM, 'completedProgramId' => self::PROGRAM_TWO, 'notCompletedProgramId' => self::PROGRAM, 'hasComingRegistration' => 'true', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PEOPLE), 'query'));
    }

    public function test_without_the_permissions_completed_program_did_not_complete_program_and_registered_for_a_coming_class_are_drawn_disabled_and_registered_for_program_is_still_offered(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));
        $words = NoPermission::WORDS;

        $plain = self::menu((string) $this->get('/admin/people')->assertOk()->getContent(), 'addFilter');
        $this->get('/admin/people?registeredForProgramId='.self::PROGRAM)->assertOk();

        $this->assertStringContainsString('disabled title="'.$words.'" data-testid="more-hasComingRegistration">Registered for a coming class<span class="visually-hidden">,</span> <span class="mh-dropdown__words">'.$words.'</span></button>', $plain);
        $this->assertStringContainsString('disabled title="'.$words.'" data-testid="more-completedProgramId">Completed program<span class="visually-hidden">,</span> <span class="mh-dropdown__words">'.$words.'</span></button>', $plain);
        $this->assertStringContainsString('disabled title="'.$words.'" data-testid="more-notCompletedProgramId">Did not complete program<span class="visually-hidden">,</span> <span class="mh-dropdown__words">'.$words.'</span></button>', $plain);
        $this->assertMatchesRegularExpression('#name="registeredForProgramId" value=""\s*checked>\s*<span>Any</span>#', self::between($plain, 'data-testid="more-registeredForProgramId"', '</div>'."\n".'                                            </div>'), 'A person who may not see programs is offered Any alone.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/programs'));
        $this->assertSame([['returnTotalSize' => 'true'], ['registeredForProgramId' => self::PROGRAM, 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PEOPLE), 'query'));
    }

    public function test_the_servers_refusal_of_a_program_is_drawn_in_place_of_the_list(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView);
        $this->api->respond('GET', self::PEOPLE, 403, self::refusal('permissionMissing', 'You don\'t have permission to filter people by a program.'));

        $page = (string) $this->get('/admin/people?registeredForProgramId='.self::PROGRAM)->assertStatus(403)->getContent();

        $words = strpos($page, 'You don&#039;t have permission to filter people by a program.');
        $this->assertNotFalse($words);
        $this->assertGreaterThan(strpos($page, 'data-testid="listBar"'), $words, 'The refusal is drawn in the list\'s place, under the bar, as every list\'s is.');
        $this->assertStringContainsString('>Registered for program<', self::menu($page, 'pill-registeredForProgramId'), 'The bar still holds the program.');
        $this->assertSame([['registeredForProgramId' => self::PROGRAM, 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', self::PEOPLE), 'query'));
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_to_the_address_as_mended_before_anything_is_read(): void
    {
        $this->holding(...self::SEES_ALL);

        $this->get('/admin/people?search=ada&status=lapsed&hasSignIn=&sort=&typo=1')->assertStatus(303)->assertRedirect(self::LIST.'?search=ada&status=lapsed');
        $this->get('/admin/people?hasSignIn=no&view=')->assertStatus(303)->assertRedirect(self::LIST.'?hasSignIn=no');

        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE), 'The list is asked only at the address as mended.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/savedViews'), 'Nothing is read for the bar of an address to mend.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));

        $this->api->always('GET', '/api/v1/savedViews', 200, self::page([]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));
        $this->get('/admin/people?hasSignIn=no&view=UnknownUnknownUnknown01')->assertStatus(303)->assertRedirect(self::LIST.'?hasSignIn=no');
        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE), 'A view\'s id the person is not listed is dropped before the list is asked.');
    }

    public function test_sort_is_a_standing_secondary_button_of_radios_saying_the_order_chosen(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $sorted = self::menu((string) $this->get('/admin/people?status=good&sort=-createdAt')->assertOk()->getContent(), 'sort');
        $plain = self::menu((string) $this->get('/admin/people')->assertOk()->getContent(), 'sort');

        $this->assertStringContainsString('<summary class="btn mh-btn--soft" aria-current="true">Sort: Newest record first', $sorted);
        $this->assertMatchesRegularExpression('#name="sort" value=""\s*>\s*<span>Default</span>#', $sorted);
        $this->assertMatchesRegularExpression('#name="sort" value="displayName"\s*>\s*<span>Display name, A to Z</span>#', $sorted);
        $this->assertMatchesRegularExpression('#name="sort" value="-createdAt"\s*checked>\s*<span>Newest record first</span>#', $sorted);
        $this->assertStringNotContainsString('Remove filter', $sorted);
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Sort<', $plain);
        $this->assertMatchesRegularExpression('#name="sort" value=""\s*checked>#', $plain);
    }

    public function test_each_built_in_view_is_a_link_and_the_button_names_the_view_only_while_the_address_is_exactly_its_own(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $lapsed = self::views((string) $this->get('/admin/people?status=lapsed&cursor=pageTwo')->assertOk()->getContent());
        $sorted = self::views((string) $this->get('/admin/people?status=lapsed&sort=displayName')->assertOk()->getContent());

        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Lapsed', $lapsed, 'The page is no part of a view.');
        $this->assertStringNotContainsString('>Built-in views<', $lapsed, 'The built-in views have no heading.');
        foreach (['?status=good&amp;view=built-in-good-standing" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Good standing', '?status=grace&amp;view=built-in-in-grace" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">In grace', '?status=lapsed&amp;view=built-in-lapsed" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn" aria-current="true">Lapsed', '?suspended=yes&amp;view=built-in-suspended" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Suspended', '?hasSignIn=no&amp;view=built-in-no-sign-in" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">No sign-in'] as $view) {
            $this->assertStringContainsString('<a class="dropdown-item'.(str_contains($view, 'aria-current') ? ' active' : '').'" href="'.self::LIST.$view.'<span class="mh-bar__builtIn" title="Built-in view.', $lapsed);
        }
        $this->assertSame(5, substr_count($lapsed, 'data-testid="builtInView"'), 'Each built-in view carries the gear.');
        $this->assertMatchesRegularExpression('#>Good standing<span class="mh-bar__builtIn" title="Built-in view\. It comes with the system and can&\#039;t be changed or deleted\. To make your own, open it and save it as a new view\." data-testid="builtInView"><svg aria-hidden="true" focusable="false"[^>]*icon-tabler-settings.*?</svg>\s*<span class="visually-hidden">Built-in view</span></span></a>#s', $lapsed, 'A small gear, with its hover text and the words a screen reader reads.');
        $this->assertStringContainsString('<p class="visually-hidden" id="listBarBuiltIn">Built-in view. It comes with the system and can&#039;t be changed or deleted. To make your own, open it and save it as a new view.</p>', $lapsed, 'A screen reader reads the hover text as each built-in view\'s description.');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $sorted, 'An order beside the view is another list.');
        $this->assertStringNotContainsString('aria-current', $sorted);
    }

    public function test_a_rows_link_carries_the_lists_address_with_its_page(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER, ['displayName' => 'Ada Sample'])]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $page = $this->get('/admin/people?status=lapsed&sort=-displayName&cursor=pageTwo')->assertOk();

        $page->assertSee('<a href="http://localhost/admin/people/'.self::OTHER.'?from=%2Fadmin%2Fpeople%3Fstatus%3Dlapsed%26sort%3D-displayName%26cursor%3DpageTwo">Ada Sample</a>', false);
    }

    public function test_with_script_off_every_menu_is_a_details_element_every_field_is_in_the_form_and_nothing_is_inline(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $response = $this->get('/admin/people?status=good');
        $bar = self::part((string) $response->getContent(), 'bar');

        $this->assertSame(substr_count($bar, '<details '), substr_count($bar, '<summary'), 'Each menu opens with its summary.');
        $this->assertSame(7, substr_count($bar, '<details class="dropdown mh-dropdown"'), 'Views, the four pills, Sort and Add filter.');
        $form = self::between($bar, '<form method="get"', '</form>');
        $this->assertSame(substr_count($form, '<input type="radio"'), substr_count($bar, '<input type="radio"'), 'Every radio is the form\'s, so Apply sends it.');
        self::assertNothingInline($response);
    }

    public function test_the_pills_and_add_filter_are_drawn_at_every_width_with_no_link_to_open_them(): void
    {
        $this->holding(...self::SEES_ALL);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        foreach (['/admin/people', '/admin/people?status=lapsed'] as $url) {
            $bar = self::part((string) $this->get($url)->assertOk()->getContent(), 'bar');

            $this->assertMatchesRegularExpression('#<div class="mh-bar__filters">\s*<div class="mh-bar__pills" role="group"#', $bar, 'The pills stand in the bar, not behind a link.');
            $pills = self::between($bar, '<div class="mh-bar__pills"', '<button type="submit"');
            $this->assertStringContainsString('data-testid="pill-status"', $pills);
            $this->assertStringContainsString('<details class="dropdown mh-dropdown" data-testid="addFilter"', $pills, 'Add filter stands with the pills.');
            $this->assertStringNotContainsString('filtersOpen', $bar, 'No link opens the filters.');
            $this->assertStringNotContainsString('#listBarFilters', $bar);
        }
    }

    public function test_a_range_of_days_and_text_are_fields_inside_their_pill_with_no_button_of_their_own(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $list = new ListDeclaration('admin.people.index', 'listPeople', filters: [
            ListFilter::days('createdFrom', 'createdBefore', 'Created')->shownFromStart(),
            ListFilter::text('note', 'Note'),
        ]);

        $bar = app(ListBars::class)->bar($list, ListReader::read($list, ['createdFrom' => '2001-02-03', 'createdBefore' => 'soon', 'note' => 'x']));
        $html = Blade::render('<x-list-bar :bar="$bar" label="Things" />', ['bar' => $bar]);

        $days = self::menu($html, 'pill-createdFrom');
        $this->assertStringContainsString('>Created: from Feb 3, 2001', $days, 'A day that is not one is dropped.');
        $this->assertMatchesRegularExpression('#<input type="date" class="form-control" id="bar-createdFrom" name="createdFrom" value="2001-02-03">#', $days);
        $this->assertMatchesRegularExpression('#<input type="date" class="form-control" id="bar-createdBefore" name="createdBefore" value="">#', $days);
        $this->assertStringNotContainsString('<button', $days);
        $text = self::menu($html, 'pill-note');
        $this->assertStringContainsString('>Note: x', $text, 'A set filter under Add filter is a pill.');
        $this->assertMatchesRegularExpression('#<input type="text" class="form-control" id="bar-note" name="note" value="x">#', $text);
        $this->assertStringContainsString('href="'.self::LIST.'?createdFrom=2001-02-03" data-mh-bar-remove>Remove filter</a>', $text);
    }

    public function test_the_persons_page_steps_through_the_list_with_the_same_filters_and_order_and_shows_its_place_and_the_way_back(): void
    {
        $this->openablePerson();
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 200, self::neighbors(['id' => self::THIRD, 'etag' => '"r020f457ef5f3f1572b688b4c589e09ed"', 'name' => 'Before Sample'], null, 12, 143));
        $from = '/admin/people?status=lapsed&sort=-displayName&cursor=pageTwo';

        $page = $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode($from))->assertOk();

        $this->assertSame(['status' => 'lapsed', 'sort' => '-displayName'], $this->api->callsTo('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors')[0]['query'], 'The neighbors are asked with the list\'s filters and order and no page.');
        $steps = self::part((string) $page->getContent(), 'stepping');
        $this->assertMatchesRegularExpression('#^<nav class="mh-steps mh-record-head__steps" aria-label="Step through the list" data-testid="stepping">\s*<span class="btn-group btn-group-sm" role="group">\s*<a class="btn btn-outline-primary" href="'.preg_quote(e($from), '#').'" title="Back to the list" data-testid="back"><svg[^>]*icon-tabler-arrow-left.*?</svg>\s*<span class="mh-steps__word">Back</span></a>#s', $steps, 'Back leads the group, to the address as it stands, its page included.');
        $this->assertMatchesRegularExpression('#<a class="btn btn-outline-primary" href="'.preg_quote('http://localhost/admin/people/'.self::THIRD.'?from='.rawurlencode($from), '#').'" rel="prev" title="Previous result" data-testid="previous"><svg[^>]*icon-tabler-chevron-left.*?</svg>\s*<span class="visually-hidden"> Previous result: Before Sample</span></a>#s', $steps);
        $this->assertMatchesRegularExpression('#<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Next result" data-testid="next"><svg[^>]*icon-tabler-chevron-right.*?</svg>\s*<span class="visually-hidden">Next result</span></span>\s*</span>\s*<span class="mh-steps__place" data-testid="place">12 of 143</span>#s', $steps, 'At the end Next is drawn disabled, and the place stands beside the group.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'href="'.e($from).'"'), 'Back is the page\'s one way back to the list.');
        $page->assertDontSee('mh-page-header__back', false);
        self::assertNothingInline($page);
    }

    public function test_the_persons_page_asks_the_neighbors_with_each_filter_on_a_program_and_a_coming_registration(): void
    {
        $this->openablePerson();
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 200, self::neighbors(null, null, 1, 1));
        $from = '/admin/people?registeredForProgramId='.self::PROGRAM.'&completedProgramId='.self::PROGRAM.'&notCompletedProgramId='.self::PROGRAM_TWO.'&hasComingRegistration=no';

        $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode($from))->assertOk();

        $this->assertSame(['registeredForProgramId' => self::PROGRAM, 'completedProgramId' => self::PROGRAM, 'notCompletedProgramId' => self::PROGRAM_TWO, 'hasComingRegistration' => 'false'], $this->api->callsTo('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors')[0]['query']);
    }

    public function test_past_the_counts_limit_the_place_says_more_than_and_a_person_no_longer_in_the_list_says_so(): void
    {
        $this->openablePerson();
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 200, self::neighbors(null, ['id' => self::THIRD, 'etag' => '"r020f457ef5f3f1572b688b4c589e09ed"', 'name' => 'After Sample'], 7, 10000, true));
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 200, self::neighbors(null, ['id' => self::THIRD, 'etag' => '"r020f457ef5f3f1572b688b4c589e09ed"', 'name' => 'After Sample'], 3, 9, false, false));

        $many = (string) $this->get('/admin/people/'.self::OTHER.'?from=%2Fadmin%2Fpeople')->getContent();
        $gone = (string) $this->get('/admin/people/'.self::OTHER.'?from=%2Fadmin%2Fpeople%3Fsuspended%3Dno')->getContent();

        $this->assertStringContainsString('>7 of more than 10,000</span>', $many);
        $this->assertStringContainsString('<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Previous result" data-testid="previous">', $many, 'At the start Previous is drawn disabled.');
        $this->assertStringContainsString('<span class="mh-steps__place" data-testid="place">No longer in this list.</span>', $gone);
        $this->assertStringNotContainsString('data-testid="place">3 of 9', $gone);
        $this->assertStringContainsString('rel="next" title="Next result" data-testid="next">', $gone);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function addressesNotChecked(): array
    {
        return [
            'with a scheme and a host' => ['https://elsewhere.example/admin/people'],
            'with a host and no scheme' => ['//elsewhere.example/admin/people'],
            'with a scheme and no host' => ['javascript:alert(1)'],
            'not a path' => ['admin/people'],
            'longer than 1,000 characters' => ['/admin/people?search='.str_repeat('a', 990)],
            'with a backslash' => ['/\\elsewhere.example/admin/people'],
        ];
    }

    #[DataProvider('addressesNotChecked')]
    public function test_a_carried_address_that_fails_a_check_draws_back_alone_and_calls_nothing(string $url): void
    {
        $this->openablePerson();

        $page = $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode($url))->assertOk();

        self::assertBackAlone((string) $page->getContent());
        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors'));
    }

    public function test_a_person_opened_another_way_draws_back_alone_to_the_list_with_nothing_set(): void
    {
        $this->openablePerson();
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors', 403, self::refusal('permissionMissing', 'You may not list people.'));

        $plain = (string) $this->get('/admin/people/'.self::OTHER)->assertOk()->getContent();
        $refused = (string) $this->get('/admin/people/'.self::OTHER.'?from=%2Fadmin%2Fpeople')->assertOk()->getContent();

        foreach ([[$plain, self::LIST], [$refused, '/admin/people']] as [$html, $list]) {
            self::assertBackAlone($html, $list);
            $this->assertStringNotContainsString('mh-page-header__back', $html, 'Back is the page\'s one way back.');
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function otherAdminPages(): array
    {
        return [
            'a path that is no registered list' => ['/admin/invoices?state=open'],
            'a page of a person, not the list' => ['/admin/people/'.self::THIRD],
        ];
    }

    #[DataProvider('otherAdminPages')]
    public function test_a_carried_address_of_another_admin_page_draws_back_alone_there_and_calls_nothing(string $url): void
    {
        $this->openablePerson();

        $steps = self::part((string) $this->get('/admin/people/'.self::OTHER.'?from='.rawurlencode($url))->assertOk()->getContent(), 'stepping');

        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="'.e($url).'" title="Back to the page you came from" data-testid="back">', $steps);
        $this->assertSame(1, substr_count($steps, '<a '), 'Back is the one link.');
        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE.'/'.self::OTHER.'/neighbors'));
    }

    /**
     * The stepping part draws Back alone, to the list of people with nothing set, and no Previous, place or Next.
     *
     * @param  string  $html  The page.
     * @param  string  $list  The list's address as Back carries it.
     */
    private static function assertBackAlone(string $html, string $list = self::LIST): void
    {
        $steps = self::part($html, 'stepping');
        self::assertStringContainsString('aria-label="Back to the list"', $steps);
        self::assertStringContainsString('<a class="btn btn-outline-primary" href="'.$list.'" title="Back to the list" data-testid="back">', $steps);
        self::assertSame(1, substr_count($steps, '<a '), 'Back is the one link.');
        foreach (['previous', 'next', 'place'] as $part) {
            self::assertStringNotContainsString('data-testid="'.$part.'"', $steps);
        }
    }

    /**
     * Sign in a person who may list and read people, and script the person's page's reads.
     */
    private function openablePerson(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->always('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['roles' => [], 'memberships' => []]));
    }

    /**
     * A program, as listPrograms answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function program(string $id, string $name): array
    {
        return [
            'id' => $id,
            'etag' => '"rf371eb1b77066eaae54a8f29a4c8ff01"', 'name' => $name, 'description' => '', 'pricingLevels' => PricingLevelAnswers::one(['amount' => 2000, 'currency' => 'USD'], ['amount' => 3500, 'currency' => 'USD'], null), 'lengthSeconds' => 7200, 'seats' => 6,
            'categories' => [], 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'effectiveTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => [], 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [], 'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'keepsMaterialsFee' => false, 'rosterScope' => 'notCompleted', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false, 'createdAt' => self::at('-30 days'), 'updatedAt' => self::at('-30 days'),
        ];
    }

    /**
     * The answer of readPersonNeighbors.
     *
     * @param  ?array{id: string, name: string}  $previous  The person before.
     * @param  ?array{id: string, name: string}  $next  The person after.
     * @param  int  $place  The person's place.
     * @param  int  $total  The total.
     * @param  bool  $more  Whether the total is more than was counted.
     * @param  bool  $inList  Whether the person is in the list.
     * @return array<string, mixed>
     */
    private static function neighbors(?array $previous, ?array $next, int $place, int $total, bool $more = false, bool $inList = true): array
    {
        return ['etag' => '"rfbbbf2ea2a259c9ad27270c6c3d15d56"', 'previous' => $previous, 'next' => $next, 'place' => $place, 'totalSize' => $total, 'totalSizeIsMore' => $more, 'inList' => $inList];
    }

    /**
     * One part of the page: the bar up to its guided tour, its row of pills, or the stepping part.
     *
     * @param  string  $html  The page.
     * @param  string  $part  `bar`, `pills` or `stepping`.
     */
    private static function part(string $html, string $part): string
    {
        $pattern = match ($part) {
            'bar' => '#<div class="mh-bar[^"]*" data-testid="listBar" id="listBar" data-mh-part data-mh-list-bar>.*?(?=<ol class="mh-tour")#s',
            'pills' => '#<div class="mh-bar__pills".*?(?=<div class="card">)#s',
            default => '#<nav class="mh-steps[^"]*"[^>]*data-testid="stepping">.*?</nav>#s',
        };
        self::assertSame(1, preg_match($pattern, $html, $found), 'The page draws its '.$part.'.');

        return $found[0] ?? '';
    }

    /**
     * One menu of the bar, by its test id.
     *
     * @param  string  $html  The page.
     * @param  string  $testId  The menu's test id.
     */
    private static function menu(string $html, string $testId): string
    {
        self::assertSame(1, preg_match('#<details class="dropdown mh-dropdown" data-testid="'.preg_quote($testId, '#').'"[^>]*>.*?</details>#s', $html, $found), 'The bar draws '.$testId.'.');

        return $found[0] ?? '';
    }

    /**
     * The Views menu of the bar, its forms and confirm boxes inside it.
     *
     * @param  string  $html  The page.
     */
    private static function views(string $html): string
    {
        return self::between($html, '<details class="dropdown mh-dropdown" data-testid="views" data-mh-tour-target="barViews">', '<form method="get"');
    }

    /**
     * The part of a page from one text to the next text after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
