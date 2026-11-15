<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FreshProofs;

/**
 * The list of people, a new person and a person's page (docs/design.md ADM-1, ADM-2, MEM-1, MEM-13,
 * MEM-14, MIG-25): what each sends the API and shows of its answers, and every refusal in the API's words.
 */
final class PeopleTest extends AdminTestCase
{
    private const string PEOPLE = '/api/v1/people';

    public function test_the_list_sends_its_search_filters_and_sort_and_pages_with_the_cursor(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPlanView, PermissionKey::MembersPersonCreate);
        $this->api->answer('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER, ['name' => 'Ada Sample', 'suspended' => true])], 'peopleNext'));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $response = $this->get('/admin/people?search=ada&standing=grace&planId=PlanPlanPlanPlanPlan01&suspended=yes&hasSignIn=no&sort=-name&standingTypo=1')->assertOk();

        $this->assertSame(['search' => 'ada', 'standing' => 'grace', 'planId' => 'PlanPlanPlanPlanPlan01', 'suspended' => 'true', 'hasSignIn' => 'false', 'sort' => '-name'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $response->assertSee('Ada Sample')->assertSee('Suspended')->assertSee('Sample plan')->assertSee('New person');
        $response->assertSee('cursor=peopleNext', false)->assertSee('search=ada', false);
        self::assertNothingInline($response);
    }

    public function test_the_list_is_a_table_that_stacks_with_a_column_only_where_the_api_answers_its_field(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->answer('GET', self::PEOPLE, 200, self::page([
            self::person(self::OTHER, ['name' => 'Ada Sample', 'standing' => 'grace']),
            self::person(self::THIRD, ['name' => 'Bo Sample', 'standing' => null, 'phone' => null]),
        ]));
        $this->api->answer('GET', self::PEOPLE, 200, self::page([['id' => self::OTHER, 'name' => 'Name Only']]));

        $full = (string) $this->get('/admin/people')->assertOk()->getContent();
        $bare = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<table class="table table-vcenter mh-table card-table" data-testid="people"\s+aria-label="People"\s*>#', $full);
        $this->assertStringContainsString('<th scope="col">Name</th>', $full);
        $this->assertStringContainsString('<th scope="col">Standing</th>', $full);
        $this->assertMatchesRegularExpression('#<td data-label="Standing"><span class="badge bg-warning-lt" data-testid="standingBadge">Payment late \(grace period\)</span>\s*</td>#', $full);
        $this->assertStringContainsString('<td data-label="Email for messages">sample@example.org</td>', $full);
        $this->assertStringContainsString('<td data-minor="" data-label="Phone">+15555550100</td>', $full, 'The phone is left out of a row as a phone draws it.');
        $this->assertStringContainsString('data-label="On record since"', $full);
        $this->assertStringContainsString('Name Only', $bare);
        foreach (['Standing</th>', 'Email for messages', 'Phone</th>', 'On record since'] as $absent) {
            $this->assertStringNotContainsString($absent, $bare, 'No column is drawn for a field the API answered for nobody on the page.');
        }
        $this->assertStringNotContainsString('table-responsive', $full, 'The table stacks on a phone and does not scroll sideways.');
    }

    public function test_a_member_shows_their_plan_and_paid_through_day_and_a_person_with_no_membership_shows_neither(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $paidThrough = (new \DateTimeImmutable('today'))->modify('+20 days');
        $this->api->answer('GET', self::PEOPLE, 200, self::page([
            self::person(self::OTHER, ['name' => 'Ada Sample', 'standing' => 'good', 'plan' => ['id' => 'PlanPlanPlanPlanPlan01', 'name' => 'Sample plan'], 'paidThrough' => $paidThrough->format('Y-m-d')]),
            self::person(self::THIRD, ['name' => 'Bo Sample', 'standing' => null, 'plan' => null, 'paidThrough' => null]),
        ]));
        $this->api->answer('GET', self::PEOPLE, 200, self::page([self::person(self::THIRD, ['name' => 'Bo Sample', 'standing' => null, 'plan' => null, 'paidThrough' => null])]));

        $full = (string) $this->get('/admin/people')->assertOk()->getContent();
        $nobodyCovered = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<thead>.*?</thead>#s', $full, $head));
        $this->assertMatchesRegularExpression('#Name</th>\s*<th scope="col">Plan</th>\s*<th scope="col">Paid through</th>\s*<th scope="col">Standing</th>#', $head[0] ?? '', 'The plan and the day stand between the name and the standing.');
        $this->assertStringContainsString('<td data-label="Plan">Sample plan</td>', $full);
        $this->assertStringContainsString('<td data-label="Paid through">'.$paidThrough->format('j M Y').'</td>', $full);
        $this->assertStringContainsString('<td data-label="Plan"></td>', $full, 'A person no membership covers has an empty plan.');
        $this->assertStringContainsString('<td data-label="Paid through"></td>', $full);
        $this->assertStringNotContainsString('<th scope="col">Plan</th>', $nobodyCovered, 'No column where nobody on the page has a membership.');
        $this->assertStringNotContainsString('<th scope="col">Paid through</th>', $nobodyCovered);
        $this->assertStringNotContainsString('table-responsive', $full, 'The table stacks on a phone, as the kit narrows it.');
    }

    public function test_standing_plan_and_order_are_chips_that_keep_the_others_drop_the_page_and_mark_what_is_chosen(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPlanView);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01')]));

        $page = (string) $this->get('/admin/people?search=ada&standing=lapsed&planId=PlanPlanPlanPlanPlan01&cursor=pageTwo')->assertOk()->getContent();

        $chip = static fn (string $query, string $label, bool $chosen = false): string => '<a class="mh-chip" href="http://localhost/admin/people'.$query.'" '.($chosen ? ' aria-current="true" ' : '').'>'.$label.'</a>';
        $this->assertMatchesRegularExpression('#<nav class="mh-chips mb-2" data-testid="standingChips" aria-label="Standing">#', $page);
        $this->assertStringContainsString($chip('?search=ada&amp;planId=PlanPlanPlanPlanPlan01', 'Every standing'), $page);
        $this->assertStringContainsString($chip('?search=ada&amp;planId=PlanPlanPlanPlanPlan01&amp;standing=lapsed', 'Lapsed', true), $page);
        $this->assertStringContainsString($chip('?search=ada&amp;planId=PlanPlanPlanPlanPlan01&amp;standing=grace', 'Payment late (grace period)'), $page);
        $this->assertMatchesRegularExpression('#<nav class="mh-chips mb-2" data-testid="planChips" aria-label="Plan">#', $page);
        $this->assertStringContainsString($chip('?search=ada&amp;standing=lapsed', 'Every plan'), $page);
        $this->assertStringContainsString($chip('?search=ada&amp;planId=PlanPlanPlanPlanPlan01&amp;standing=lapsed', 'Sample plan', true), $page);
        $this->assertMatchesRegularExpression('#<nav class="mh-chips" data-testid="sortChips" aria-label="Order">#', $page);
        $this->assertStringContainsString($chip('?search=ada&amp;planId=PlanPlanPlanPlanPlan01&amp;standing=lapsed', 'Default order', true), $page);
        $this->assertStringContainsString($chip('?search=ada&amp;planId=PlanPlanPlanPlanPlan01&amp;standing=lapsed&amp;sort=-createdAt', 'Newest record first'), $page);
        $this->assertStringNotContainsString('cursor=pageTwo&amp;', $page, 'A chip starts the list again at its first page.');
        foreach (['standing', 'planId', 'sort'] as $name) {
            $this->assertDoesNotMatchRegularExpression('#<(select|input type="radio")[^>]*name="'.$name.'"#', $page, $name.' is a chip, not a field.');
        }
        self::assertNothingInline($this->get('/admin/people?standing=good'));
    }

    public function test_a_person_who_may_not_see_plans_gets_no_plan_chips_and_is_told_the_list_is_kept_to_one_plan(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $page = $this->get('/admin/people?planId=PlanPlanPlanPlanPlan01')->assertOk();

        $page->assertDontSee('data-testid="planChips"', false)->assertSee('data-testid="planFilter"', false)->assertSee('Showing the people on one plan.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_the_yes_or_no_filters_are_plain_choices_and_the_search_the_chips_and_the_filters_keep_each_other(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->always('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $filtered = (string) $this->get('/admin/people?search=ada&standing=lapsed&hasSignIn=yes&sort=-createdAt')->assertOk()->getContent();
        $plain = (string) $this->get('/admin/people')->assertOk()->getContent();

        foreach (['suspended', 'hasSignIn', 'hasChatAccount'] as $name) {
            $this->assertDoesNotMatchRegularExpression('#<select[^>]*name="'.$name.'"#', $filtered, 'No dropdown asks '.$name.'.');
            $this->assertMatchesRegularExpression('#<input type="radio" id="'.$name.'-0" name="'.$name.'" value=""#', $filtered);
        }
        $this->assertMatchesRegularExpression('#name="hasSignIn" value="yes"\s+checked#', $filtered);
        $this->assertSame(1, preg_match('#<form method="get"[^>]*data-testid="peopleSearch">(.*?)</form>#s', $filtered, $found));
        $search = $found[1] ?? '';
        $this->assertStringContainsString('<input type="hidden" name="standing" value="lapsed">', $search, 'A search keeps the filters that are on.');
        $this->assertStringContainsString('<input type="hidden" name="sort" value="-createdAt">', $search);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary">Find</button>', $search);
        $this->assertSame(1, preg_match('#<form method="get"[^>]*class="mh-filters__form"[^>]*>(.*?)</form>#s', $filtered, $found));
        $choices = $found[1] ?? '';
        $this->assertStringContainsString('<input type="hidden" name="search" value="ada">', $choices, 'The filters keep the search.');
        $this->assertStringContainsString('<input type="hidden" name="standing" value="lapsed">', $choices, 'The filters keep the chips chosen.');
        $this->assertStringContainsString('<input type="hidden" name="sort" value="-createdAt">', $choices);
        $this->assertMatchesRegularExpression('#class="mh-filters mh-filters--open" data-testid="peopleFilters" id="peopleFilters"#', $filtered, 'Filters that are on are drawn open on a phone.');
        $this->assertStringContainsString('1 on', $filtered);
        $this->assertMatchesRegularExpression('#class="mh-filters" data-testid="peopleFilters" id="peopleFilters"#', $plain);
        $this->assertStringNotContainsString('type="hidden" name="search"', $plain);
    }

    public function test_an_empty_list_says_so_and_offers_the_one_thing_to_do(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPersonCreate);
        $this->api->always('GET', self::PEOPLE, 200, self::page([]));

        $matching = $this->get('/admin/people?standing=lapsed')->assertOk();
        $none = $this->get('/admin/people')->assertOk();

        $matching->assertSee('data-testid="noPeople"', false)->assertSee('Nobody matches.')->assertSee('href="http://localhost/admin/people">Show everyone</a>', false);
        $none->assertSee('Nobody is on record yet.')->assertSee('href="http://localhost/admin/people/new" data-mh-modal>Add the first person</a>', false)->assertDontSee('Show everyone');
    }

    public function test_new_person_opens_in_a_modal_over_the_list_and_its_page_is_one_form_with_one_save(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPersonCreate);
        $this->api->answer('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $list = $this->get('/admin/people')->assertOk();
        $form = $this->get('/admin/people/new', [AnswerModal::HEADER => '1'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $list->assertSee('href="http://localhost/admin/people/new" data-mh-modal data-testid="newPerson">New person</a>', false);
        $html = (string) $form->getContent();
        $this->assertSame(1, substr_count($html, 'data-mh-modal-body'));
        $this->assertSame(1, preg_match('#<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="New person".*?</section>#s', $html, $found));
        $body = $found[0] ?? '';
        $this->assertStringContainsString('action="http://localhost/admin/people" data-testid="createPerson">', $body);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/people" data-mh-modal-close>Cancel</a>', $body);
        $this->assertSame(1, substr_count($body, 'type="submit"'), 'One Save.');
        $this->assertStringContainsString('>Add the person</button>', $body);
        $this->assertStringContainsString('name="idempotencyKey"', $body);
        $this->assertStringNotContainsString('type="password"', $html);
        self::assertEveryFormCarriesTheToken($form);
        self::assertNothingInline($form);
    }

    public function test_a_new_person_from_the_modal_refused_is_drawn_again_in_it_and_saved_goes_to_their_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonCreate);
        $this->api->answer('POST', self::PEOPLE, 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the person a name.']));
        $this->api->answer('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER), 'possibleDuplicates' => []]);
        $modal = [AnswerModal::HEADER => '1'];

        $this->from('/admin/people')->post('/admin/people', ['name' => ' ', 'phone' => '+15555550123'], $modal)
            ->assertStatus(303)->assertRedirect('http://localhost/admin/people/new');
        $again = (string) $this->get('/admin/people/new', $modal)->assertOk()->getContent();
        $saved = $this->from('/admin/people')->post('/admin/people', ['name' => 'New Person'], $modal);

        $this->assertMatchesRegularExpression('#<div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="malformed">#', $again);
        $this->assertStringContainsString('Give the person a name.', $again);
        $this->assertStringContainsString('value="+15555550123"', $again, 'What was typed is put back.');
        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/people/'.self::OTHER);
        $this->assertSame('The person was added.', session(AdminFeedback::DONE));
        $this->assertCount(2, $this->api->callsTo('POST', self::PEOPLE));
    }

    public function test_the_persons_page_leads_with_its_actions_and_a_refused_suspension_opens_its_box_again_with_the_reason(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersSecondFactorReset, PermissionKey::MembersMembershipView);
        $this->api->always('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['name' => 'To Suspend', 'secondFactorSetUp' => true, 'standing' => 'good']));
        $this->api->always('GET', self::PEOPLE.'/'.self::OTHER.'/memberships', 200, self::page([]));
        $this->api->answer('PUT', self::PEOPLE.'/'.self::OTHER.'/suspension', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['reason' => 'Say why.']));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $this->from('/admin/people/'.self::OTHER)->post('/admin/people/'.self::OTHER.'/suspension', ['reason' => 'Kept words'])->assertRedirect('http://localhost/admin/people/'.self::OTHER);
        $refused = (string) $this->get('/admin/people/'.self::OTHER)->assertOk()->getContent();

        $page->assertSeeInOrder(['<h1 class="page-title">To Suspend</h1>', 'Good', 'mh-page-header__actions', 'Suspend', 'Reset the second factor', 'class="mh-split"', 'data-testid="record"', 'data-testid="memberships"'], false);
        $page->assertSee('Suspend To Suspend?')->assertSee('action="http://localhost/admin/people/'.self::OTHER.'/suspension"', false);
        $this->assertDoesNotMatchRegularExpression('#id="suspend" data-mh-confirm-action\s+data-testid="suspend"\s+open#', (string) $page->getContent());
        $this->assertMatchesRegularExpression('#id="suspend" data-mh-confirm-action\s+data-testid="suspend"\s+open\s*>#', $refused, 'The box is drawn open, so the field the API named is seen.');
        $this->assertStringContainsString('>Kept words</textarea>', $refused);
        $this->assertStringContainsString('Say why.', $refused);
        $page->assertSee('data-testid="noMemberships"', false)->assertDontSee('data-bs-toggle', false);
    }

    public function test_a_later_page_of_people_is_asked_with_its_cursor_as_the_cursor(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->answer('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $this->get('/admin/people?cursor=pageTwo&hasChatAccount=yes')->assertOk();

        $this->assertSame(['hasChatAccount' => 'true', 'cursor' => 'pageTwo'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
    }

    public function test_a_search_the_api_refuses_is_shown_above_the_list_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->answer('GET', self::PEOPLE, 400, self::refusal('malformed', 'A search is at least two letters.', ['search' => 'Type at least two letters.']));

        $this->get('/admin/people?search=a')->assertStatus(400)->assertSee('A search is at least two letters.')->assertSee('data-testid="peopleFilters"', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_the_list_is_not_offered_to_a_person_who_may_not_list_people_and_the_api_refuses_it(): void
    {
        $this->holding(PermissionKey::SystemQueueWork);
        $this->api->answer('GET', self::PEOPLE, 403, self::refusal('permissionMissing', 'You may not list people.'));

        $response = $this->get('/admin/people')->assertForbidden();

        $response->assertDontSee('<span class="nav-link-title">People</span>', false);
        $response->assertSee('You may not list people.')->assertDontSee('New person');
    }

    public function test_a_new_person_is_sent_as_typed_and_their_page_warns_of_the_people_they_look_like(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonMerge);
        $this->api->answer('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER), 'possibleDuplicates' => [['id' => self::THIRD, 'name' => 'Looks Alike']]]);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER));

        $this->post('/admin/people', [
            'name' => 'New Person',
            'email' => 'new@example.org',
            'phone' => '',
            'dateOfBirth' => self::on('-20 years'),
            'postalAddress' => ['lines' => ['1 Sample Street', '', ''], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => '', 'phone' => '', 'relationship' => ''],
        ])->assertStatus(303)->assertRedirect('http://localhost/admin/people/'.self::OTHER);

        $this->assertSame([
            'name' => 'New Person',
            'email' => 'new@example.org',
            'phone' => null,
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => null,
            'dateOfBirth' => self::on('-20 years'),
        ], $this->api->callsTo('POST', self::PEOPLE)[0]['body']);
        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $page->assertSee('data-testid="looksLike"', false)->assertSee('Looks Alike');
        $page->assertSee('href="http://localhost/admin/people/'.self::THIRD.'/merges/'.self::OTHER.'"', false);
    }

    public function test_a_new_person_whose_answer_cannot_be_read_says_it_may_have_gone_through_and_never_to_try_again(): void
    {
        $this->holding(PermissionKey::MembersPersonCreate);
        $this->api->answerOutsideTheContract('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER)]);

        $page = $this->post('/admin/people', ['name' => 'New Person']);

        $page->assertStatus(500)->assertSee('data-testid="errorPage"', false)->assertSee('may have gone through');
        $this->assertStringNotContainsStringIgnoringCase('try again', (string) $page->getContent());
        $this->assertCount(1, $this->api->callsTo('POST', self::PEOPLE));
    }

    public function test_a_refused_new_person_comes_back_with_the_field_marked_and_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPersonCreate);
        $this->api->answer('POST', self::PEOPLE, 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['email' => 'This is not an email address.']));

        $this->post('/admin/people', ['name' => 'Kept Name', 'email' => 'not an address'])->assertRedirect('http://localhost/admin/people/new');
        $page = $this->get('/admin/people/new')->assertOk();

        $page->assertSee('This is not an email address.')->assertSee('value="Kept Name"', false)->assertSee('value="not an address"', false);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="create-email"/', (string) $page->getContent());
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_persons_page_shows_only_the_fields_the_api_answers(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 200, ['id' => self::OTHER, 'name' => 'Name Only']);

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $page->assertSee('Name Only');
        foreach (['Email for messages', 'Date of birth', 'Signs in with', 'Suspended', 'On record since', 'data-testid="guardians"', 'data-testid="detailsForm"'] as $absent) {
            $page->assertDontSee($absent, false);
        }
        $this->assertSame([self::PEOPLE.'/'.self::OTHER, '/api/v1/tokens/current', self::PEOPLE.'/'.self::ME.'/permissions', '/api/v1/organization', self::PEOPLE.'/'.self::ME], array_column($this->api->calls, 'path'), 'Nothing beside the record and what every page reads (who is signed in, for the account menu, and what they may do) is asked of a person who may not see it.');
    }

    public function test_a_persons_page_shows_each_part_the_person_may_see(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonList, PermissionKey::MembersMembershipView, PermissionKey::SystemRoleView, PermissionKey::MessagesRecordView, PermissionKey::MembersMembershipAssign);
        $person = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('GET', $person, 200, self::person(self::OTHER, [
            'householdId' => 'HouseHouseHouseHouse01',
            'suspended' => true,
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-3 days'), 'suspendedByPersonId' => self::ME],
        ]));
        $this->api->answer('GET', $person.'/possibleDuplicates', 200, self::page([['id' => self::THIRD, 'name' => 'Near Twin']]));
        $this->api->answer('GET', '/api/v1/households/HouseHouseHouseHouse01', 200, ['id' => 'HouseHouseHouseHouse01', 'payer' => ['id' => self::THIRD, 'name' => 'The Payer'], 'people' => [['id' => self::OTHER, 'name' => 'Sample Person'], ['id' => self::THIRD, 'name' => 'The Payer']], 'plan' => null]);
        $this->api->answer('GET', $person.'/memberships', 200, self::page([self::membership('MemberMemberMember0001')], 'moreMemberships'));
        $this->api->answer('GET', $person.'/givenRoles', 403, self::refusal('secondFactorNeeded', 'Give your second factor again to see roles.'));
        $this->api->answer('POST', '/api/v1/frontendProofs/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);
        $this->api->answer('GET', $person.'/messages', 200, self::page([['id' => 'MessageMessageMessag01', 'notificationKey' => 'membership.lapsed', 'channel' => 'email', 'sentAt' => self::at('-4 days'), 'state' => 'bounced', 'test' => false]]));

        $page = $this->get('/admin/people/'.self::OTHER.'?rolesCursor=rolesAt')->assertOk();

        $page->assertSee('Left the door propped open.')->assertSee('Near Twin')->assertSee('The Payer')->assertSee('Membership lapsed')->assertSee('Bounced');
        $page->assertSee('Give your second factor again to see roles.')->assertSee('Assign a membership')
            ->assertSee('data-testid="confirmDialog"', false)->assertSee('href="#confirmDialog"', false);
        $page->assertSee('href="http://localhost/admin/people/'.self::OTHER.'/memberships/new" data-mh-modal>Assign a membership</a>', false);
        $page->assertSee('membershipsCursor=moreMemberships', false)->assertSee('rolesCursor=rolesAt', false);
        $this->assertSame(['cursor' => 'rolesAt'], $this->api->callsTo('GET', $person.'/givenRoles')[0]['query']);
        $page->assertDontSee('data-testid="suspensionForm"', false)->assertDontSee('data-testid="correctForms"', false);
        self::assertNothingInline($page);
    }

    public function test_a_person_not_found_is_the_apis_refusal_with_its_status(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 404, self::refusal('notFound', 'That was not found.'));

        $this->get('/admin/people/'.self::OTHER)->assertNotFound()->assertSee('That was not found.')->assertDontSee('A developer message');
    }

    public function test_what_the_import_source_is_in_charge_of_is_read_only_with_the_reason_and_the_rest_is_entered(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate, PermissionKey::MembersPersonCorrect);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('GET', $path, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'email' => 'kept@example.org']));
        $this->api->answer('PATCH', $path, 200, self::person(self::OTHER, ['inChargeElsewhere' => true]));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/details', [
            'postalAddress' => ['lines' => ['1 Sample Street', '', ''], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => ''],
        ])->assertSessionHas('admin.done', 'The details were saved.');

        $page->assertSee('data-testid="inChargeElsewhere"', false)->assertSee('Email and phone are managed in the system you are importing from. Change them there.');
        $page->assertSee('data-testid="importedDetails"', false)->assertSee('kept@example.org');
        $page->assertDontSee('name="email"', false)->assertDontSee('name="phone"', false)->assertDontSee('<fieldset disabled>', false);
        $page->assertSee('name="postalAddress[city]"', false)->assertSee('name="emergencyContact[name]"', false)->assertSee('Save the details');
        $page->assertSee('data-testid="correctImported"', false)->assertDontSee('Change the name')->assertDontSee('Change the date of birth');
        $this->assertSame([
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199'],
        ], $this->api->callsTo('PATCH', $path)[0]['body'], 'The email address and the phone the import keeps are not sent.');
    }

    public function test_changed_details_are_sent_whole_and_a_refusal_is_shown_in_the_apis_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('PATCH', $path, 200, self::person(self::OTHER));
        $this->api->answer('PATCH', $path, 422, self::refusal('inChargeElsewhere', 'The import source is in charge of these details.'));
        $this->api->answer('GET', $path, 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/details', [
            'email' => '',
            'phone' => '+15555550123',
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => 'Sister'],
        ])->assertSessionHas('admin.done', 'The details were saved.');
        $this->post('/admin/people/'.self::OTHER.'/details', ['phone' => '+15555550123'])->assertStatus(303);

        $this->assertSame([
            'email' => null,
            'phone' => '+15555550123',
            'postalAddress' => null,
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => 'Sister'],
        ], $this->api->callsTo('PATCH', $path)[0]['body']);
        $this->get('/admin/people/'.self::OTHER)->assertSee('data-code="inChargeElsewhere"', false)->assertSee('The import source is in charge of these details.');
    }

    public function test_a_details_save_sends_only_the_parts_typed_otherwise_than_the_page_was_drawn_with(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonUpdate);
        $path = self::PEOPLE.'/'.self::OTHER;
        $contact = ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => 'Sister'];
        $this->api->answer('GET', $path, 200, self::person(self::OTHER, ['emergencyContact' => $contact]));
        $this->api->answer('PATCH', $path, 200, self::person(self::OTHER));
        $address = ['lines' => ['', '', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''];
        $drawn = ['email' => 'sample@example.org', 'phone' => '+15555550100', 'postalAddress' => $address, 'emergencyContact' => $contact];

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/details', [...$drawn, 'drawn' => $drawn])->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->post('/admin/people/'.self::OTHER.'/details', [...$drawn, 'phone' => '+15555550123', 'drawn' => $drawn])->assertSessionHas('admin.done', 'The details were saved.');

        $page->assertSee('name="drawn[email]" value="sample@example.org"', false)->assertSee('name="drawn[emergencyContact][relationship]" value="Sister"', false);
        $this->assertCount(1, $this->api->callsTo('PATCH', $path));
        $this->assertSame(['phone' => '+15555550123'], $this->api->callsTo('PATCH', $path)[0]['body'], 'The parts typed as drawn are left as they are now, someone else\'s change to them included.');
    }

    public function test_the_date_of_birth_is_not_offered_to_a_person_who_may_correct_it_but_not_see_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonCorrect);
        $person = self::person(self::OTHER);
        unset($person['dateOfBirth']);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 200, $person);

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $page->assertSee('data-testid="correctForms"', false)->assertSee('Change the name');
        $page->assertDontSee('data-testid="dateOfBirthForm"', false)->assertDontSee('Change the date of birth')->assertDontSee('Left empty, none is on record.');
    }

    public function test_the_name_and_the_date_of_birth_are_corrected_where_the_api_allows(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonCorrect);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->answer('PUT', $path.'/name', 200, self::person(self::OTHER, ['name' => 'Right Name']));
        $this->api->answer('PUT', $path.'/dateOfBirth', 200, self::person(self::OTHER));
        $this->api->answer('PUT', $path.'/name', 422, self::refusal('inChargeElsewhere', 'The import source is in charge of the name.'));
        $this->api->answer('GET', $path, 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/name', ['name' => 'Right Name'])->assertSessionHas('admin.done', 'The name was changed.');
        $this->post('/admin/people/'.self::OTHER.'/dateOfBirth', ['dateOfBirth' => ''])->assertSessionHas('admin.done', 'The date of birth was changed.');
        $this->post('/admin/people/'.self::OTHER.'/name', ['name' => 'Another'])->assertStatus(303);

        $this->assertSame(['name' => 'Right Name'], $this->api->callsTo('PUT', $path.'/name')[0]['body']);
        $this->assertSame(['dateOfBirth' => null], $this->api->callsTo('PUT', $path.'/dateOfBirth')[0]['body']);
        $page = $this->get('/admin/people/'.self::OTHER)->assertSee('The import source is in charge of the name.');
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_guardian_is_found_on_the_roll_added_and_removed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonList, PermissionKey::MembersGuardianManage);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->always('GET', $path, 200, self::person(self::OTHER, ['name' => 'Young Sample', 'guardians' => [['id' => self::THIRD, 'name' => 'Grown Up', 'email' => 'grown@example.org', 'phone' => '+15555550142']]]));
        $this->api->always('GET', $path.'/possibleDuplicates', 200, self::page([]));
        $this->api->answer('GET', self::PEOPLE, 200, self::page([self::person(self::ME, ['name' => 'Found Adult', 'email' => 'found@example.org'])], 'moreFound'));
        $this->api->answer('GET', self::PEOPLE, 200, self::page([self::person('FoundFoundFoundFound02', ['name' => 'Found Adult'])]));
        $this->api->answer('PUT', $path.'/guardians/'.self::ME, 204);
        $this->api->answer('PUT', $path.'/guardians/'.self::ME, 422, self::refusal('guardianNotAdult', 'A guardian is an adult on record.'));
        $this->api->answer('DELETE', $path.'/guardians/'.self::THIRD, 204);

        $page = $this->get('/admin/people/'.self::OTHER.'?find=found')->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/guardians', ['guardianPersonId' => self::ME])->assertSessionHas('admin.done', 'The guardian was added.');
        $this->post('/admin/people/'.self::OTHER.'/guardians', ['guardianPersonId' => self::ME])->assertSessionHas('admin.refusal');
        $this->post('/admin/people/'.self::OTHER.'/guardians/'.self::THIRD.'/removal')->assertSessionHas('admin.done', 'The guardian was removed.');

        $next = $this->get('/admin/people/'.self::OTHER.'?find=found&findCursor=moreFound')->assertOk();

        $this->assertSame(['search' => 'found', 'limit' => '10'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $this->assertSame(['search' => 'found', 'cursor' => 'moreFound', 'limit' => '10'], $this->api->callsTo('GET', self::PEOPLE)[1]['query']);
        $page->assertSee('Found Adult')->assertSee('found@example.org')->assertSee('href="http://localhost/admin/people/'.self::ME.'"', false);
        $page->assertSee('id="addGuardian-'.self::ME.'"', false)->assertSee('Add Found Adult as Young Sample\'s guardian?');
        $page->assertSee('href="http://localhost/admin/people/'.self::OTHER.'?find=found&amp;findCursor=moreFound"', false);
        $next->assertSee('href="http://localhost/admin/people/'.self::OTHER.'?find=found"', false)->assertSee('id="addGuardian-FoundFoundFoundFound02"', false);
        $this->assertMatchesRegularExpression('#<li[^>]*data-testid="foundPerson"[^>]*>(?:(?!</li>).)*<details class="mh-confirm-action" id="addGuardian-'.self::ME.'"(?:(?!</li>).)*<h3 class="mh-modal__title"[^>]*>Add Found Adult as Young Sample&\#039;s guardian\?</h3>(?:(?!</li>).)*<form#s', (string) $page->getContent(), 'A guardian is added only from the box that names both people.');
        $this->assertDoesNotMatchRegularExpression('#<li[^>]*data-testid="foundPerson"[^>]*>(?:(?!<details).)*<form#s', (string) $page->getContent(), 'No form stands in the row outside that box.');
        $page->assertSee('grown@example.org')->assertSee('+15555550142')->assertSee('Remove Grown Up as a guardian?');
        $page->assertSee('id="removeGuardian-'.self::THIRD.'"', false)->assertSee('action="http://localhost/admin/people/'.self::OTHER.'/guardians/'.self::THIRD.'/removal"', false);
        $this->assertCount(2, $this->api->callsTo('PUT', $path.'/guardians/'.self::ME));
        $this->assertCount(1, $this->api->callsTo('DELETE', $path.'/guardians/'.self::THIRD));
    }

    public function test_the_merge_page_shows_both_records_and_asks_whose_sign_in_is_kept(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonMergeWithSignIn);
        $this->api->answer('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['name' => 'Kept One', 'signInAddress' => 'kept@example.org']));
        $this->api->answer('GET', self::PEOPLE.'/'.self::THIRD, 200, self::person(self::THIRD, ['name' => 'Merged One']));

        $page = $this->get('/admin/people/'.self::OTHER.'/merges/'.self::THIRD)->assertOk();

        $page->assertSee('Merged One will be merged into Kept One.');
        $page->assertSee('name="keepSignInOfPersonId" value="'.self::OTHER.'"', false)->assertDontSee('value="'.self::THIRD.'" required', false);
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_merge_with_no_sign_in_kept_is_merge_people_and_its_refusal_comes_back_to_the_merge(): void
    {
        $this->holding(PermissionKey::MembersPersonMerge);
        $this->api->answer('POST', self::PEOPLE.'/'.self::OTHER.'/merges', 200, self::person(self::OTHER));
        $this->api->answer('POST', self::PEOPLE.'/'.self::OTHER.'/merges', 422, self::refusal('signInOnRecord', 'One of the records has a sign-in: choose whose is kept.'));

        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)->assertSessionHas('admin.done', 'The records were merged.');
        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/merges/'.self::THIRD);

        $this->assertSame(['mergedPersonId' => self::THIRD], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/merges')[0]['body']);
    }

    public function test_a_merge_that_keeps_a_sign_in_is_merge_people_with_sign_in(): void
    {
        $this->holding(PermissionKey::MembersPersonMergeWithSignIn);
        $this->api->answer('POST', self::PEOPLE.'/'.self::OTHER.'/signInMerges', 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD])
            ->assertSessionHas('admin.done', 'The records were merged.');

        $this->assertSame(['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/signInMerges')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/merges'));
    }

    public function test_a_merge_that_keeps_a_sign_in_asks_a_fresh_proof_for_the_kept_record_and_sends_both_ids_again(): void
    {
        $this->holding(PermissionKey::MembersPersonMergeWithSignIn);
        $merges = self::PEOPLE.'/'.self::OTHER.'/signInMerges';
        $this->api->answer('POST', $merges, 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, ['id' => 'ProofProofProofProof01', 'action' => 'Merge two records.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendProofs/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', $merges, 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD])
            ->assertRedirect();
        $asked = $this->api->callsTo('POST', '/api/v1/frontendProofs')[0]['body'];
        $this->assertIsArray($asked);
        $this->assertSame('mergePeopleWithSignIn', $asked['operationId']);
        $this->assertSame(['personId' => self::OTHER], $asked['pathParameters']);
        $state = session(FreshProofs::DIALOG_KEY.'.state');
        $this->assertIsString($state);
        $this->post('/admin/people/'.self::OTHER.'/merges', [FreshProofs::STATE_FIELD => $state, FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '123456'])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)->assertSessionHas('admin.done', 'The records were merged.');

        $sent = $this->api->callsTo('POST', $merges);
        $this->assertCount(2, $sent);
        $this->assertSame(['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD], $sent[1]['body']);
    }
}
