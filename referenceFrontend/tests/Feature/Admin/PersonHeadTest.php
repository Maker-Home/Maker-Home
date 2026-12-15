<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\PersonSections;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\InPlace;

/**
 * The head of the admin's page of one person (docs/design.md ADM-2, PAY-32): the name, the standing, the
 * plan with the day it is paid through, a suspension's moment and reason, the acts on the whole person in
 * More, each acting in place, and the links to the page's sections, Billing flagged while something is
 * overdue and its section closed to a caller who may not see a person's money; opened from another page of
 * the admin screens, Back alone leads there and every press keeps it.
 */
final class PersonHeadTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    /** The person's version tag after a change made since the page was drawn. */
    private const string NEWER = '"r9c9c9c9c9c9c9c9c9c9c9c9c9c9c9c9c"';

    /** The server's words for a save over a version changed since it was read. */
    private const string CHANGED = 'Someone changed this since you opened it. Open it again and make your change there.';

    public function test_the_head_shows_the_standing_the_plan_and_its_paid_through_day_and_the_section_links_with_billing_flagged_overdue(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView);
        $paidThrough = self::on('+20 days');
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'displayName' => 'Head Person', 'status' => 'good', 'plan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"rce40f2688104db14c5761fb6d3bfb607"', 'name' => 'Sample plan'], 'paidThrough' => $paidThrough,
            'balance' => self::balance(4000, 1500),
        ]));
        $this->answerOtherSections(self::OTHER);

        $page = $this->get(self::PAGE)->assertOk();

        $day = (new \DateTimeImmutable($paidThrough))->format('j M Y');
        $page->assertSeeInOrder(['data-testid="recordHead"', 'data-testid="back">', 'Back</span></a>', '<h1 class="page-title">Head Person</h1>', 'Good standing', 'Sample plan, paid through '.$day, 'data-testid="sectionLinks"', 'data-testid="sectionOverview"'], false);
        $this->assertMatchesRegularExpression('#href="\#billing"[^>]*>Billing <span[^>]*data-testid="sectionFlag"[^>]*>Overdue</span>#', (string) $page->getContent());
        $page->assertDontSee('data-testid="money"', false)->assertDontSee('Their account');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/photo'), 'The Overview reads no photo of a person who has none.');
        self::assertNothingInline($page);
    }

    public function test_billing_is_not_flagged_while_nothing_is_overdue(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['balance' => self::balance(4000, 0)]));
        $this->answerOtherSections(self::OTHER);

        $this->get(self::PAGE)->assertOk()->assertSee('data-mh-record-link="billing">Billing<', false)->assertDontSee('data-testid="sectionFlag"', false);
    }

    public function test_billing_is_closed_to_a_caller_who_may_not_see_money_and_a_plan_not_paid_for_shows_no_day(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $person = self::person(self::OTHER, ['plan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"rce40f2688104db14c5761fb6d3bfb607"', 'name' => 'Sample plan'], 'paidThrough' => null, 'balance' => self::balance(4000, 1500)]);
        unset($person['contactPoints']);
        $this->api->respond('GET', self::PERSON, 200, $person);

        $page = $this->get(self::PAGE)->assertOk()->assertSee('data-testid="planLine">Sample plan</span>', false)->assertDontSee('paid through');
        $page->assertDontSee('data-testid="sectionFlag"', false)->assertDontSee('Overdue');

        foreach ([PersonSections::BILLING, PersonSections::MESSAGES] as $section) {
            $this->assertStringContainsString(NoPermission::WORDS, PersonPageAnswers::section((string) $page->getContent(), $section), $section);
        }
    }

    public function test_a_suspended_person_shows_when_and_why_and_is_reinstated_from_the_head(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'suspended' => true, 'status' => 'suspended',
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-3 days'), 'suspendedBy' => null],
        ]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['<h1 class="page-title">', 'data-testid="suspendedBadge"', 'data-testid="suspensionLine">Suspended <time', '. Reason: Left the door propped open.', 'data-testid="more"', 'Reinstate'], false);
        $page->assertSee('Reinstate Sample Person?')->assertSee('Their standing returns to what their payments give.');
        $page->assertDontSee('Lift the suspension')->assertDontSee('You may be asked to confirm it is you')->assertDontSee('Suspended by');
        $page->assertSee('. Reason: Left the door propped open.</span>', false);
    }

    public function test_the_suspension_line_names_who_suspended_them_with_a_link_where_the_read_gives_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'suspended' => true, 'status' => 'suspended',
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-3 days'), 'suspendedBy' => ['id' => self::THIRD, 'etag' => '"re16533db0b17b797e135cd59308dab44"', 'name' => 'Sample Admin']],
        ]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'suspended' => true, 'status' => 'suspended',
            'suspension' => ['reason' => 'Left the door propped open', 'suspendedAt' => self::at('-3 days'), 'suspendedBy' => ['id' => self::THIRD, 'etag' => '"re16533db0b17b797e135cd59308dab44"', 'name' => 'Sample Admin']],
        ]));

        $named = $this->get(self::PAGE)->assertOk();
        $unclosed = $this->get(self::PAGE)->assertOk();

        $named->assertSee('. Reason: Left the door propped open. Suspended by <a href="http://localhost/admin/people/'.self::THIRD.'" data-testid="suspendedBy">Sample Admin</a>.</span>', false);
        $unclosed->assertSee('. Reason: Left the door propped open. Suspended by <a href="http://localhost/admin/people/'.self::THIRD.'"', false);
    }

    public function test_the_suspend_and_reset_boxes_say_in_one_sentence_what_happens(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersSecondFactorReset);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('They lose access now and are signed out everywhere.')->assertSee('Reset second factor');
        $page->assertSeeInOrder(['They are signed out everywhere and set up a new one at their next sign-in.', 'data-testid="tokensKeepWorking">Their personal access tokens keep working.</p>'], false);
        $page->assertDontSee('data-testid="suspensionLine"', false)->assertDontSee('You may be asked to confirm it is you');
    }

    public function test_more_holds_merge_reset_and_resend_then_a_divider_and_suspend_and_merge_leads_to_merge_records(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonMerge, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersSecondFactorReset);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true]));

        $head = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personHead');

        $this->assertMatchesRegularExpression('#data-testid="more".*href="http://localhost'.self::PAGE.'/merges/find"[^>]*data-testid="merge"[^>]*>.*Merge.*data-testid="resetSecondFactor".*data-testid="temporaryPassword".*data-testid="emailLink".*class="dropdown-divider.*data-testid="suspend"#s', $head);
        $this->assertMatchesRegularExpression('#<a [^>]*href="http://localhost'.self::PAGE.'/merges/find"[^>]*data-mh-modal#', $head, 'Merge opens Merge records in the modal.');
        $this->assertStringContainsString('data-testid="save"', $head, 'The page is the person\'s form, saved by Save.');
        $this->assertStringNotContainsString('>Edit<', $head, 'It has no Edit.');
    }

    public function test_set_temporary_password_is_a_shown_once_form_of_its_own_page_and_is_drawn_disabled_with_why(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonSetTemporaryPassword);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'sample@example.org']));

        $head = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personHead');

        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/signInSessions/temporaryPasswords/'.self::OTHER.'" data-mh-page(="")? data-mh-shown-once(="")?>#', $head, 'Its answer is a whole page, sent by the browser itself.');
        $this->assertStringContainsString('Set a temporary password for Sample Person?', $head);
        $this->assertStringContainsString('Their password stops working and they are signed out everywhere.', $head);

        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $noAddress = $this->get(self::PAGE)->assertOk();
        $noAddress->assertSee('<button type="button" class="dropdown-item mh-dropdown__off" disabled title="They have no sign-in address." data-testid="temporaryPassword">', false);

        $this->answerOtherSections(self::ME);
        $this->api->respond('GET', '/api/v1/people/'.self::ME, 200, self::person(self::ME, ['signInAddress' => 'me@example.org']));
        $this->get('/admin/people/'.self::ME)->assertOk()->assertSee('disabled title="This is you. Change your password under Sign-in and security." data-testid="temporaryPassword"', false);
    }

    public function test_set_temporary_password_is_drawn_disabled_for_a_caller_without_its_permission(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'sample@example.org']));

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'temporaryPassword');
        $page->assertDontSee('/admin/signInSessions/temporaryPasswords/', false);
    }

    public function test_every_section_is_on_the_one_page_at_open_and_no_tab_has_an_address(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->answerOtherSections(self::OTHER);

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $head = InPlace::part($html, 'personHead');
        $this->assertStringContainsString('<ul role="tablist">', $head, 'The head\'s row is a tab list.');
        preg_match_all('#<a href="\#(\w+)" id="\1Tab" role="tab" aria-controls="\1" aria-selected="(true|false)" data-mh-record-link="\1">(\w+)#', $head, $tabs, PREG_SET_ORDER);
        $this->assertSame([
            [PersonSections::OVERVIEW, 'true', 'Overview'], [PersonSections::BILLING, 'false', 'Billing'], [PersonSections::ACCESS, 'false', 'Access'],
            [PersonSections::REGISTRATIONS, 'false', 'Events'], [PersonSections::VIOLATIONS, 'false', 'Violations'], [PersonSections::MESSAGES, 'false', 'Messages'],
            [PersonSections::DETAILS, 'false', 'Details'], [PersonSections::ACCOUNT, 'false', 'Account'], [PersonSections::ACTIVITY, 'false', 'Activity'],
        ], array_map(static fn (array $tab): array => [$tab[1], $tab[2], $tab[3]], $tabs), 'Nine tabs, each a link to its section, in the order an admin opens them, Overview open.');
        foreach (array_column($tabs, 1) as $section) {
            $this->assertNotSame('', PersonPageAnswers::section($html, $section), $section.' stands on the page.');
        }
        foreach (['data-testid="summary"', 'data-testid="accessCards"', 'data-testid="registrations"', 'data-testid="channels"', 'data-testid="activity"'] as $card) {
            $this->assertStringContainsString($card, $html, 'Each section\'s cards are on the page when it opens.');
        }
        foreach (['/access', '/registrations', '/messages', '/activity', '/billing'] as $tab) {
            $this->get(self::PAGE.$tab)->assertNotFound();
        }
    }

    public function test_the_page_has_back_to_the_list_of_people_as_its_one_way_back(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<nav class="mh-steps mh-record-head__steps" aria-label="Back to the list" data-testid="stepping">\s*<span class="btn-group btn-group-sm" role="group">\s*<a class="btn btn-outline-primary" href="http://localhost/admin/people" title="Back to the list" data-testid="back">#', $html);
        $this->assertStringNotContainsString('mh-page-header__back', $html);
        $this->assertStringNotContainsString('data-testid="previous"', $html);
    }

    public function test_merge_is_drawn_disabled_for_a_caller_who_may_search_the_roll_but_not_merge(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'merge');
    }

    public function test_merge_is_drawn_disabled_for_a_caller_who_may_merge_but_not_search_the_roll_it_opens(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonMerge);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'merge');
    }

    public function test_the_page_loads_the_script_that_fits_a_modals_fields_and_the_heads(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<script src="/assets/formFits\.js\?v=\d+" defer></script>#', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/recordHead\.js\?v=\d+" defer></script>#', $html);
    }

    public function test_suspend_acts_in_place_redrawing_the_head_and_the_memberships_and_a_refusal_is_drawn_in_the_head(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'memberships' => []]));
        $this->api->respond('POST', self::PERSON.'/suspend', 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, [
            'etag' => self::NEWER, 'suspended' => true, 'status' => 'suspended', 'secondFactorSetUp' => true, 'memberships' => [],
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-1 minute'), 'suspendedBy' => null],
        ]));
        $this->api->respond('POST', self::PERSON.'/suspend', 409, self::refusal('alreadySuspended', 'This person is already suspended.'));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => []]));

        $before = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personHead');
        $this->call('POST', self::PAGE.'/suspension', ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPerson::STANDING);
        $this->call('POST', self::PAGE.'/suspension', ['reason' => 'Again.', 'etag' => self::NEWER], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))->assertRedirect('http://localhost'.self::PAGE);
        $refused = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent(), 'personActs');

        $this->assertStringContainsString('data-mh-target="'.ShowPerson::STANDING.'"', $before, 'Suspend names the parts that show the standing.');
        $this->assertStringContainsString('data-testid="suspendedBadge"', $parts['personHead']);
        $this->assertStringContainsString('Reinstate Sample Person?', $parts['personHead']);
        InPlace::assertDisabledIn($parts['personHead'], 'resetSecondFactor');
        $this->assertStringContainsString('data-testid="noMemberships"', $parts['membershipsList']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertStringContainsString('This person is already suspended.', $refused, 'The refusal is drawn under the head.');
        $this->assertCount(2, $this->api->callsTo('POST', self::PERSON.'/suspend'));
        $this->assertSame([self::PERSON_TAG, self::NEWER], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('POST', self::PERSON.'/suspend')),
            'Suspend sends the tag it was drawn with.');
        $this->assertStringContainsString('name="etag" value="'.e(self::NEWER).'"', $parts['personHead'], 'The head is drawn again with the tag the change left.');
        $this->assertStringContainsString('id="personDetails"', $parts['personDetails'], 'The form, which carries the tag too, is drawn again.');
    }

    public function test_suspend_on_a_person_opened_from_the_list_keeps_previous_next_and_the_place_in_the_redrawn_head(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PERSON.'/suspend', 200, self::person(self::OTHER, ['suspended' => true]));
        $neighbors = ['etag' => '"rfbbbf2ea2a259c9ad27270c6c3d15d56"', 'previous' => ['id' => self::THIRD, 'etag' => '"r020f457ef5f3f1572b688b4c589e09ed"', 'name' => 'Before Sample'],
            'next' => ['id' => self::ME, 'etag' => '"r6d73549a04af20d32ca36d82f949f66a"', 'name' => 'After Sample'], 'place' => 3, 'totalSize' => 40, 'totalSizeIsMore' => false, 'inList' => true];
        $this->api->always('GET', self::PERSON.'/neighbors', 200, $neighbors);
        $opened = 'http://localhost'.self::PAGE.'?from='.rawurlencode('/admin/people?status=lapsed');

        $head = InPlace::part((string) $this->get($opened)->assertOk()->getContent(), 'personHead');
        $this->assertMatchesRegularExpression('#action="'.preg_quote(e('http://localhost'.self::PAGE.'/suspension?from='.rawurlencode('/admin/people?status=lapsed')), '#').'"#', $head, 'Suspend carries the list the page was opened from.');
        $response = $this->call('POST', self::PAGE.'/suspension?from='.rawurlencode('/admin/people?status=lapsed'), ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::STANDING, $opened))
            ->assertNoContent();
        $goes = (string) $response->headers->get(RespondToModal::GO_HEADER);
        $redrawn = InPlace::part((string) $this->get($goes, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent(), 'personHead');

        $this->assertStringContainsString('from=', $goes, 'The press goes back to the page with its list.');
        $this->assertStringContainsString('data-testid="previous"', $redrawn);
        $this->assertStringContainsString('data-testid="next"', $redrawn);
        $this->assertStringContainsString('data-testid="place">3 of 40</span>', $redrawn);
        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/suspend'));
    }

    public function test_a_person_opened_from_another_admin_page_goes_back_there_and_every_press_keeps_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersSignInSessionDelete);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->always('GET', self::PERSON.'/signInSessions', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->always('GET', self::PERSON.'/personalTokens', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->respond('DELETE', self::PERSON.'/signInSessions', 204);
        $from = '/admin/memberships/'.self::THIRD;
        $kept = '?from='.rawurlencode($from);

        $this->get(self::PAGE, ['Referer' => 'http://localhost'.$from])->assertRedirect('http://localhost'.self::PAGE.$kept);
        $html = (string) $this->get(self::PAGE.$kept)->assertOk()->getContent();

        $this->assertStringContainsString('href="'.e($from).'" title="Back to the page you came from" data-testid="back"', InPlace::part($html, 'personHead'));
        $this->assertStringContainsString('action="'.e('http://localhost/admin/signInSessions/people/'.self::OTHER.$kept).'"', $html, 'Sign out everywhere carries where the page was opened from.');
        $this->delete('/admin/signInSessions/people/'.self::OTHER.$kept)->assertRedirect('http://localhost'.self::PAGE.$kept);
    }

    public function test_a_suspension_over_a_change_made_since_is_drawn_under_the_head_in_the_servers_words_with_the_person_as_they_stand_and_the_tag_it_was_sent_with(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->respond('POST', self::PERSON.'/suspend', 412, self::refusal('changedSinceRead', self::CHANGED));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['etag' => self::NEWER, 'displayName' => 'Renamed Since']));

        $this->call('POST', self::PAGE.'/suspension', ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))
            ->assertRedirect('http://localhost'.self::PAGE);
        $parts = InPlace::parts((string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent(), ShowPerson::STANDING);
        $head = $parts['personHead'];

        $this->assertStringContainsString(self::CHANGED, $parts['personActs'], 'The refusal is drawn under the head.');
        $this->assertStringContainsString('Suspend Renamed Since?', $head, 'The head is drawn from the person as they now stand.');
        $this->assertStringContainsString('data-testid="suspend" open=""', $head, 'The box is drawn open beside the refusal.');
        $this->assertStringContainsString('name="etag" value="'.e(self::PERSON_TAG).'"', $head, 'The box keeps the tag it was sent with until the person is opened again.');
        $this->assertSame(self::PERSON_TAG, $this->api->callsTo('POST', self::PERSON.'/suspend')[0]['headers']['If-Match'] ?? null);
    }

    public function test_reinstate_acts_in_place_redrawing_the_head(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->respond('POST', self::PERSON.'/reinstate', 200, self::person(self::OTHER, ['status' => 'good']));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['status' => 'good']));

        $this->call('POST', self::PAGE.'/reinstatement', ['etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPerson::STANDING);

        $this->assertStringNotContainsString('data-testid="suspendedBadge"', $parts['personHead']);
        $this->assertStringContainsString('Suspend Sample Person?', $parts['personHead']);
        $this->assertStringContainsString('hidden', $parts['membershipsList'], 'A card the caller may not see is drawn as an empty part.');
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/reinstate'), 'The suspension is lifted once.');
    }

    public function test_reset_second_factor_acts_in_place_redrawing_the_head_and_the_sign_in_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersSecondFactorReset);
        $this->api->respond('POST', self::PERSON.'/secondFactors/reset', 204);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => false]));

        $this->call('POST', '/admin/signInSessions/secondFactorResets/'.self::OTHER, [], [], [], InPlace::pressed(ShowPerson::SECOND_FACTOR, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::SECOND_FACTOR))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPerson::SECOND_FACTOR);

        $this->assertStringNotContainsString('Reset second factor', $parts['personHead']);
        $this->assertStringContainsString('Not set up', $parts['personSignIn']);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/secondFactors/reset'), 'The second factor is reset once.');
    }

    public function test_every_part_a_press_of_the_head_or_a_pager_names_is_on_the_page_for_a_caller_who_may_open_no_other_section(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersSecondFactorReset);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        foreach ([ShowPerson::STANDING, ShowPerson::SECOND_FACTOR, ShowPerson::PAGED] as $parts) {
            foreach (explode(' ', $parts) as $part) {
                $this->assertMatchesRegularExpression('#id="'.$part.'"[^>]*data-mh-part#', $html, $part.' is on the page, so the press acts in place.');
            }
        }
    }

    /**
     * A balance as the API answers it, in US dollars.
     *
     * @param  int  $owed  What is owed, in cents.
     * @param  int  $overdue  What of it is overdue, in cents.
     * @return array<string, mixed>
     */
    private static function balance(int $owed, int $overdue): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];

        return ['owed' => $money($owed), 'overdue' => $money($overdue), 'inCredit' => $money(0), 'awaitingDecision' => $money(0)];
    }
}
