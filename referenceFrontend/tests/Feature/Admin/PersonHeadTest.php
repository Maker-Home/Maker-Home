<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Tests\Support\InPlace;

/**
 * The head of the admin's pages for one person and its tabs (docs/design.md ADM-2, PAY-32): the name, the
 * standing, the plan with the day it is paid through, a suspension's moment and reason, the acts on the
 * whole person, and the tabs Overview and Billing, Billing offered only to a caller who may see a person's
 * money and flagged while something is overdue. The page names no account and reads only the person.
 */
final class PersonHeadTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    /** The parts a tab names. */
    private const string TABS = 'tabHead tabStrip tabPanel';

    /** The person's version tag after a change made since the page was drawn. */
    private const string NEWER = '"r9c9c9c9c9c9c9c9c9c9c9c9c9c9c9c9c"';

    /** The server's words for a save over a version changed since it was read. */
    private const string CHANGED = 'Someone changed this since you opened it. Open it again and make your change there.';

    public function test_the_head_shows_the_standing_the_plan_and_its_paid_through_day_and_the_tabs_with_billing_flagged_overdue(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView);
        $paidThrough = self::on('+20 days');
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'displayName' => 'Head Person', 'standing' => 'good', 'plan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"rce40f2688104db14c5761fb6d3bfb607"', 'name' => 'Sample plan'], 'paidThrough' => $paidThrough,
            'balance' => self::balance(4000, 1500),
        ]));

        $page = $this->get(self::PAGE)->assertOk();

        $day = (new \DateTimeImmutable($paidThrough))->format('j M Y');
        $page->assertSeeInOrder(['data-testid="back">', 'Back</span></a>', '<h1 class="page-title">Head Person</h1>', 'Good standing', 'Sample plan, paid through '.$day, 'aria-label="Pages of', 'class="mh-split"'], false);
        $this->assertMatchesRegularExpression('#href="http://localhost/admin/people/'.self::OTHER.'"[^>]*\saria-current="page"\s*>Overview</a>#', (string) $page->getContent());
        $page->assertSee('href="http://localhost/admin/people/'.self::OTHER.'/billing" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab  id="tab-admin-billing-payer"  >Billing <span class="badge bg-danger-lt ms-1">Overdue</span></a>', false);
        $page->assertDontSee('data-testid="money"', false)->assertDontSee('Their account')->assertDontSee('/account"', false);
        $this->assertSame([self::PERSON], array_values(array_filter(array_column($this->api->calls, 'path'), static fn (string $path): bool => str_starts_with($path, '/api/v1/people'))), 'The head reads nothing beside the person, and the Overview no photo of a person who has none.');
        self::assertNothingInline($page);
    }

    public function test_billing_is_not_flagged_while_nothing_is_overdue(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['balance' => self::balance(4000, 0)]));

        $this->get(self::PAGE)->assertOk()->assertSee('aria-label="Pages of', false)->assertSee('>Billing</a>', false)->assertDontSee('Overdue');
    }

    public function test_billing_is_drawn_disabled_for_a_caller_who_may_not_see_money_and_a_plan_not_paid_for_shows_no_day(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $person = self::person(self::OTHER, ['plan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"rce40f2688104db14c5761fb6d3bfb607"', 'name' => 'Sample plan'], 'paidThrough' => null]);
        unset($person['contactPoints']);
        $this->api->answer('GET', self::PERSON, 200, $person);

        $this->get(self::PAGE)->assertOk()->assertSee('<a class="opacity-50" aria-disabled="true" title="'.NoPermission::WORDS.'">Billing<span class="visually-hidden">', false)
            ->assertDontSee('>Messages</a>', false)->assertSee('data-testid="planLine">Sample plan</span>', false)->assertDontSee('paid through');
    }

    public function test_a_suspended_person_shows_when_and_why_and_is_reinstated_from_the_head(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'suspended' => true, 'standing' => 'suspended',
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-3 days'), 'suspendedBy' => null],
        ]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['<h1 class="page-title">', 'data-testid="suspendedBadge"', 'data-testid="suspensionLine">Suspended <time', '. Reason: Left the door propped open.', 'mh-page-header__actions', 'Reinstate'], false);
        $page->assertSee('Reinstate Sample Person?')->assertSee('Their standing returns to what their payments give.');
        $page->assertDontSee('Lift the suspension')->assertDontSee('You may be asked to confirm it is you')->assertDontSee('Suspended by');
        $page->assertSee('. Reason: Left the door propped open.</span>', false);
    }

    public function test_the_suspension_line_names_who_suspended_them_with_a_link_where_the_read_gives_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'suspended' => true, 'standing' => 'suspended',
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-3 days'), 'suspendedBy' => ['id' => self::THIRD, 'etag' => '"re16533db0b17b797e135cd59308dab44"', 'name' => 'Sample Admin']],
        ]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'suspended' => true, 'standing' => 'suspended',
            'suspension' => ['reason' => 'Left the door propped open', 'suspendedAt' => self::at('-3 days'), 'suspendedBy' => ['id' => self::THIRD, 'etag' => '"re16533db0b17b797e135cd59308dab44"', 'name' => 'Sample Admin']],
        ]));

        $named = $this->get(self::PAGE)->assertOk();
        $unclosed = $this->get(self::PAGE)->assertOk();

        $named->assertSee('. Reason: Left the door propped open. Suspended by <a href="http://localhost/admin/people/'.self::THIRD.'" data-testid="suspendedBy">Sample Admin</a>.</span>', false);
        $unclosed->assertSee('. Reason: Left the door propped open. Suspended by <a href="http://localhost/admin/people/'.self::THIRD.'"', false);
    }

    public function test_the_suspend_and_reset_boxes_say_in_one_sentence_what_happens(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersSecondFactorReset);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSee('They lose access now and are signed out everywhere.')->assertSee('Reset second factor');
        $page->assertSeeInOrder(['They are signed out everywhere and set up a new one at their next sign-in.', 'data-testid="tokensKeepWorking">Their personal access tokens keep working.</p>'], false);
        $page->assertDontSee('data-testid="suspensionLine"', false)->assertDontSee('You may be asked to confirm it is you');
    }

    public function test_merge_stands_in_the_head_beside_suspend_on_every_tab_and_leads_to_merge_records(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonMerge, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        $overview = $this->get(self::PAGE)->assertOk();
        $messages = $this->get(self::PAGE.'/messages')->assertOk();

        foreach ([$overview, $messages] as $page) {
            $page->assertSeeInOrder(['mh-page-header__actions', 'Suspend', 'href="http://localhost'.self::PAGE.'/merges" data-mh-modal data-mh-page data-testid="merge">Merge</a>', 'aria-label="Pages of'], false);
        }
    }

    public function test_every_tab_has_back_to_the_list_of_people_as_its_one_way_back_and_no_back_link_in_its_header(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        foreach ([self::PAGE, self::PAGE.'/messages'] as $tab) {
            $html = (string) $this->get($tab)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('#<nav class="mh-steps mb-2" aria-label="Back to the list" data-testid="stepping">\s*<span class="btn-group btn-group-sm" role="group">\s*<a class="btn btn-outline-primary" href="http://localhost/admin/people" data-testid="back">#', $html, $tab);
            $this->assertStringNotContainsString('mh-page-header__back', $html, $tab);
            $this->assertStringNotContainsString('data-testid="previous"', $html, $tab);
        }
    }

    public function test_merge_is_drawn_disabled_for_a_caller_who_may_search_the_roll_but_not_merge(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'merge');
    }

    public function test_merge_is_drawn_disabled_for_a_caller_who_may_merge_but_not_search_the_roll_it_opens(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonMerge);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        self::assertControlDisabled($this->get(self::PAGE)->assertOk(), 'merge');
    }

    public function test_each_tab_that_opens_a_form_in_a_modal_loads_the_script_that_fits_its_fields(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        foreach ([self::PAGE, self::PAGE.'/messages'] as $tab) {
            $this->assertMatchesRegularExpression('#<script src="/assets/formFits\.js\?v=\d+" defer></script>#', (string) $this->get($tab)->assertOk()->getContent(), $tab);
        }
    }

    public function test_suspend_acts_in_place_redrawing_the_head_and_the_memberships_and_a_refusal_is_drawn_in_the_head(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'memberships' => []]));
        $this->api->answer('POST', self::PERSON.'/suspend', 200, self::person(self::OTHER, ['suspended' => true]));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, [
            'etag' => self::NEWER, 'suspended' => true, 'standing' => 'suspended', 'secondFactorSetUp' => true, 'memberships' => [],
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-1 minute'), 'suspendedBy' => null],
        ]));
        $this->api->answer('POST', self::PERSON.'/suspend', 409, self::refusal('alreadySuspended', 'This person is already suspended.'));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['memberships' => []]));

        $before = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personHead');
        $this->call('POST', self::PAGE.'/suspension', ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPerson::STANDING);
        $this->call('POST', self::PAGE.'/suspension', ['reason' => 'Again.', 'etag' => self::NEWER], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))->assertRedirect('http://localhost'.self::PAGE);
        $refused = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent(), 'personHead');

        $this->assertStringContainsString('data-mh-target="'.ShowPerson::STANDING.'"', $before, 'Suspend names the parts that show the standing.');
        $this->assertStringContainsString('data-testid="suspendedBadge"', $parts['personHead']);
        $this->assertStringContainsString('Reinstate Sample Person?', $parts['personHead']);
        InPlace::assertDisabledIn($parts['personHead'], 'resetSecondFactor');
        $this->assertStringContainsString('data-testid="noMemberships"', $parts['membershipsList']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The person is suspended and has been signed out everywhere.</div>', $html);
        $this->assertStringContainsString('This person is already suspended.', $refused, 'The refusal is drawn in the head, beside the box.');
        $this->assertCount(2, $this->api->callsTo('POST', self::PERSON.'/suspend'));
        $this->assertSame([self::PERSON_TAG, self::NEWER], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('POST', self::PERSON.'/suspend')),
            'Suspend sends the tag it was drawn with.');
        $this->assertStringContainsString('name="etag" value="'.e(self::NEWER).'"', $parts['personHead'], 'The head is drawn again with the tag the change left.');
        $this->assertStringContainsString('id="personDetails"', $parts['personDetails'], 'The Details card, which carries the tag too, is drawn again.');
    }

    public function test_a_suspension_over_a_change_made_since_is_drawn_in_the_head_in_the_servers_words_with_the_person_as_they_stand_and_the_tag_it_was_sent_with(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->answer('POST', self::PERSON.'/suspend', 412, self::refusal('changedSinceRead', self::CHANGED));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['etag' => self::NEWER, 'displayName' => 'Renamed Since']));

        $this->call('POST', self::PAGE.'/suspension', ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))
            ->assertRedirect('http://localhost'.self::PAGE);
        $head = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent(), 'personHead');

        $this->assertStringContainsString(self::CHANGED, $head);
        $this->assertStringContainsString('Suspend Renamed Since?', $head, 'The head is drawn from the person as they now stand.');
        $this->assertStringContainsString('data-testid="suspend" open=""', $head, 'The box is drawn open beside the refusal.');
        $this->assertStringContainsString('name="etag" value="'.e(self::PERSON_TAG).'"', $head, 'The box keeps the tag it was sent with until the person is opened again.');
        $this->assertSame(self::PERSON_TAG, $this->api->callsTo('POST', self::PERSON.'/suspend')[0]['headers']['If-Match'] ?? null);
    }

    public function test_reinstate_acts_in_place_redrawing_the_head(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate);
        $this->api->answer('POST', self::PERSON.'/reinstate', 200, self::person(self::OTHER, ['standing' => 'good']));
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['standing' => 'good']));

        $this->call('POST', self::PAGE.'/reinstatement', ['etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::STANDING, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::STANDING))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPerson::STANDING);

        $this->assertStringNotContainsString('data-testid="suspendedBadge"', $parts['personHead']);
        $this->assertStringContainsString('Suspend Sample Person?', $parts['personHead']);
        $this->assertStringContainsString('hidden', $parts['membershipsList'], 'A card the caller may not see is drawn as an empty part.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">The suspension was lifted.</div>', $html);
        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/reinstate'), 'The suspension is lifted once.');
    }

    public function test_reset_second_factor_acts_in_place_redrawing_the_head_and_the_sign_in_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersSecondFactorReset);
        $this->api->answer('POST', self::PERSON.'/secondFactors/reset', 204);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['signInAddress' => 'signs@example.org', 'secondFactorSetUp' => false]));

        $this->call('POST', '/admin/sessions/secondFactorResets/'.self::OTHER, [], [], [], InPlace::pressed(ShowPerson::SECOND_FACTOR, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPerson::SECOND_FACTOR))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPerson::SECOND_FACTOR);

        $this->assertStringNotContainsString('Reset second factor', $parts['personHead']);
        $this->assertStringContainsString('Not set up', $parts['personSignIn']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The second factor was reset.', $html);
        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/secondFactors/reset'), 'The second factor is reset once.');
    }

    public function test_suspend_on_the_messages_tab_names_parts_that_tab_does_not_draw_so_it_is_sent_once_as_a_page_to_the_overview(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersSecondFactorReset);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER, ['secondFactorSetUp' => true, 'memberships' => []]));
        $this->api->answer('POST', self::PERSON.'/suspend', 200, self::person(self::OTHER, ['suspended' => true]));

        $html = (string) $this->get(self::PAGE.'/messages')->assertOk()->getContent();
        $this->post(self::PAGE.'/suspension', ['reason' => 'Left the door propped open.', 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost'.self::PAGE);

        $this->assertStringContainsString('data-mh-target="'.ShowPerson::STANDING.'"', InPlace::part($html, 'personHead'));
        $this->assertStringContainsString('data-mh-target="'.ShowPerson::SECOND_FACTOR.'"', InPlace::part($html, 'personHead'));
        $this->assertStringNotContainsString('id="membershipsList"', $html, 'The tab draws no memberships, so the script leaves Suspend and Reinstate to the browser.');
        $this->assertStringNotContainsString('id="personSignIn"', $html, 'The tab draws no Sign-in card, so the script leaves Reset second factor to the browser.');
        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/suspend'), 'Sent once, as a page, and the Overview is drawn.');
    }

    public function test_a_tab_reads_its_page_and_redraws_the_strip_and_the_region_under_the_head_and_nothing_above(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->always('GET', self::PERSON, 200, self::person(self::OTHER));

        $overview = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $read = $this->get(self::PAGE.'/messages', InPlace::read(self::TABS))->assertOk();
        $messages = (string) $read->getContent();

        foreach ([self::PAGE => $overview, self::PAGE.'/messages' => $messages] as $tab => $html) {
            $strip = InPlace::part($html, 'tabStrip');
            $this->assertSame(substr_count($strip, ' href='), substr_count($strip, 'data-mh-target="'.self::TABS.'" data-mh-tab'), $tab.': each tab names the strip and the region it redraws.');
            $this->assertStringNotContainsString('id="personHead"', InPlace::part($html, 'tabPanel'), $tab.': the head stays above the region.');
            $this->assertStringNotContainsString('id="personHead"', $strip, $tab);
            $this->assertLessThan(strpos($html, 'id="tabStrip"'), strpos($html, 'id="personHead"'), $tab.': the head stands above the strip.');
        }
        $this->assertMatchesRegularExpression('#href="http://localhost'.self::PAGE.'/messages"[^>]*\saria-current="page"\s*>Messages</a>#', InPlace::part($messages, 'tabStrip'), 'The redrawn strip marks the tab shown.');
        $this->assertStringContainsString('data-testid="linkChatAccount"', InPlace::part($messages, 'tabPanel'), 'The region holds the tab\'s page.');
        $this->assertStringNotContainsString('data-testid="linkChatAccount"', $overview);
        $this->assertStringNotContainsString('id="tabHead"', $messages, 'The person\'s head is the same on every tab, so it is not redrawn.');
    }

    public function test_a_redrawn_strip_draws_the_flag_of_a_tab(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::MoneyAccountView, PermissionKey::MoneyAccountMineView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER, ['balance' => self::balance(4000, 1500)]));
        $flagged = InPlace::part((string) $this->get(self::PAGE, InPlace::read(self::TABS))->assertOk()->getContent(), 'tabStrip');

        $this->assertStringContainsString('>Billing <span class="badge bg-danger-lt ms-1">Overdue</span></a>', $flagged);
    }

    public function test_a_redrawn_strip_draws_the_tab_the_person_may_not_open_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $disabled = InPlace::part((string) $this->get(self::PAGE, InPlace::read(self::TABS))->assertOk()->getContent(), 'tabStrip');

        $this->assertStringContainsString('<a class="opacity-50" aria-disabled="true" title="'.NoPermission::WORDS.'">Billing<span class="visually-hidden">', $disabled);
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
