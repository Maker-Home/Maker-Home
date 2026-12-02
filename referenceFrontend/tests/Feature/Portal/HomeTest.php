<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\ApiClient\PermissionKey;
use App\Enums\PortalMenuPlace;
use App\Http\Controllers\Portal\Home\ShowHome;
use App\Http\Middleware\AnswerModal;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalMenu;
use App\Support\Portal\PortalMenuEntry;
use App\Support\Portal\PortalSlots;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;

/**
 * The portal's home (App\Http\Controllers\Portal\Home\ShowHome): the person's name, their standing in
 * plain words, a block from registering for missed classes with the day it ends, the warning for a missed
 * class with Acknowledge, the cards and banners later packages add, and what the page hands the portal's script to
 * keep for the offline page; and the member's shell every portal page is drawn in: the bar and its groups,
 * the account menu under the person's name, and the switch to the admin pages for a person with a role.
 */
final class HomeTest extends PortalTestCase
{
    /** The tests of the website directory's operations, skipped while it is switched off until its form is decided again (DIR-1 to DIR-5). */
    private const array SWITCHED_OFF = ['test_a_member_who_may_search_the_directory_finds_no_directory_page_and_no_entry_in_the_menu'];

    #[\Override]
    protected function setUp(): void
    {
        if (in_array($this->name(), self::SWITCHED_OFF, true)) {
            $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
        }
        parent::setUp();
    }

    public function test_nobody_signed_in_is_sent_to_sign_in_and_back(): void
    {
        $this->get('/portal')->assertRedirect('http://localhost/signIn?returnTo=%2Fportal');
        $this->assertSame([], $this->api->calls);
    }

    public function test_the_home_has_one_hidden_main_heading_and_says_where_the_membership_stands(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample'], [self::membershipAnswer('good', 'Sample monthly')]);

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertDontSee('Hello, Ada Sample');
        $response->assertDontSee('data-testid="greeting"', false);
        $html = (string) $response->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('<h1 class="visually-hidden" data-testid="pageTitle">Home</h1>', $html);
        $response->assertSee('Your membership is in good standing.');
        $response->assertSee('Plan: Sample monthly');
        $response->assertSee('data-mh-keep data-name="Ada Sample" data-standing="Your membership is in good standing."', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.$this->personId));
    }

    /**
     * Each standing the API derives, and the sentence the home says for it.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function standings(): array
    {
        return [
            'good' => ['good', 'Your membership is in good standing.'],
            'grace' => ['grace', 'A payment is late. Your membership is in its grace period and still counts until the grace period ends.'],
            'pending' => ['pending', 'Your membership has not started yet.'],
            'lapsed' => ['lapsed', 'Your membership has lapsed: it is no longer paid for.'],
            'suspended' => ['suspended', 'Your membership is suspended.'],
            'ended' => ['ended', 'Your membership has ended.'],
        ];
    }

    /**
     * @param  string  $standing  The standing the API answers.
     * @param  string  $sentence  What the home says.
     */
    #[DataProvider('standings')]
    public function test_each_standing_is_told_in_plain_words(string $standing, string $sentence): void
    {
        $this->signInAsMember([], [self::membershipAnswer($standing)]);

        $this->get('/portal')->assertOk()->assertSee($sentence);
    }

    public function test_the_members_header_draws_the_organizations_logo_beside_the_name_and_the_mark_where_it_has_none(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $this->api->answer('GET', '/api/v1/organization', 200, A::organization('UTC', A::organizationLogo()));

        $withoutLogo = $this->get('/portal')->assertOk();
        $this->app->forgetScopedInstances();
        $withLogo = $this->get('/portal')->assertOk();

        $withLogo->assertSee('href="http://localhost/portal" id="siteBrand" data-mh-part data-testid="organizationName"><img class="mh-header__logo" src="http://localhost/organization/logos/'.A::id('logo').'" alt="" width="320" height="80" data-testid="organizationLogo"><span class="mh-header__name">Sample organization</span></a>', false);
        $withoutLogo->assertDontSee('mh-header__logo', false)->assertSee('<span class="mh-header__mark" aria-hidden="true"></span><span class="mh-header__name">Sample organization</span>', false);
    }

    public function test_the_newest_membership_that_has_not_ended_is_the_one_told(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('ended', 'Old plan'), self::membershipAnswer('grace', 'Current plan')]);

        $this->get('/portal')->assertOk()->assertSee('Plan: Current plan')->assertSee('grace period')->assertDontSee('Old plan');
    }

    public function test_a_person_whose_membership_is_in_force_is_told_its_standing_from_their_record_alone(): void
    {
        $this->signInAsMember(['standing' => 'good', 'plan' => ['id' => A::id('plan'), 'etag' => '"rfc27062dd2afa8b578f4dd48edfdf6c9"', 'name' => 'Sample plan'], 'paidThrough' => self::day('+20 days')], [self::membershipAnswer('good')]);

        $response = $this->get('/portal')->assertOk();

        $response->assertSee('Your membership is in good standing.')->assertSee('Plan: Sample plan')->assertSee('data-testid="paidThrough"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/memberships'), 'The record carries the memberships not ended.');
    }

    public function test_a_person_whose_memberships_have_all_ended_is_told_it_has_ended_and_not_that_they_have_none(): void
    {
        $this->signInAsMember(['standing' => 'ended', 'plan' => ['id' => A::id('plan'), 'etag' => '"rfc27062dd2afa8b578f4dd48edfdf6c9"', 'name' => 'Old plan'], 'paidThrough' => self::day('-40 days')], []);

        $response = $this->get('/portal')->assertOk();

        $response->assertSee('Your membership has ended.')->assertDontSee('You have no membership.')->assertSee('Plan: Old plan')->assertSee('data-testid="paidThrough"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/memberships'), 'The record\'s standing tells it, with no other call.');
    }

    public function test_a_person_no_membership_ever_covered_is_told_they_have_none(): void
    {
        $this->signInAsMember(['standing' => null, 'plan' => null, 'paidThrough' => null], []);

        $this->get('/portal')->assertOk()->assertSee('You have no membership.')->assertDontSee('has ended')->assertDontSee('Plan:');
    }

    public function test_a_person_no_membership_ever_covered_is_offered_to_become_a_member(): void
    {
        $this->signInAsMember(['standing' => null, 'plan' => null, 'paidThrough' => null], []);

        $this->get('/portal')->assertOk()->assertSee('<a class="btn btn-primary mt-3" href="http://localhost/join" data-testid="standingJoin">Become a member</a>', false)
            ->assertDontSee('data-testid="standingManage"', false);
    }

    public function test_a_person_whose_memberships_all_ended_is_offered_to_join_again_as_themselves(): void
    {
        $this->signInAsMember(['standing' => 'ended', 'plan' => ['id' => A::id('plan'), 'etag' => '"rfc27062dd2afa8b578f4dd48edfdf6c9"', 'name' => 'Old plan'], 'paidThrough' => self::day('-40 days')], []);

        $this->get('/portal')->assertOk()->assertSee('<a class="btn btn-primary mt-3" href="http://localhost/join" data-testid="standingJoin">Join again</a>', false)
            ->assertDontSee('data-testid="standingManage"', false);
    }

    public function test_a_member_whose_membership_lapsed_is_offered_to_join_again_and_to_manage_it(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('lapsed')]);

        $this->get('/portal')->assertOk()->assertSee('data-testid="standingJoin">Join again</a>', false)->assertSee('data-testid="standingManage"', false);
    }

    public function test_a_member_in_good_standing_is_not_offered_to_join_and_is_led_to_manage_their_membership_on_payments(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="standingJoin"', false)->assertSeeText('Paid through')
            ->assertSee('<a class="btn btn-outline-primary" href="http://localhost/portal/payments" data-testid="standingManage">Manage membership</a>', false)
            ->assertDontSee('data-testid="standingKeep"', false);
    }

    public function test_a_canceled_membership_says_the_day_it_ends_and_offers_to_keep_it(): void
    {
        $this->signInAsMember([], [['endsOn' => self::day('+20 days'), 'canceledAt' => A::MOMENT] + self::membershipAnswer('good')]);

        $page = $this->get('/portal')->assertOk();

        $page->assertSee('data-testid="endsOn">Ends on '.CarbonImmutable::now('UTC')->modify('+20 days')->format('j F Y').'</p>', false)->assertDontSee('data-testid="paidThrough"', false);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost/portal/memberships/'.A::id('membershipgood').'/cancellation" data-testid="standingKeep" data-mh-target="homeStanding">.*name="_method" value="DELETE".*name="from" value="home".*Keep membership</button>#s', $html);
    }

    public function test_keeping_from_the_home_sends_it_and_comes_back_to_the_home(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $path = '/api/v1/memberships/'.A::id('membershipgood').'/reactivate';
        $this->api->answer('POST', $path, 200, self::membershipAnswer('good'));

        $this->delete('/portal/memberships/'.A::id('membershipgood').'/cancellation', ['etag' => '"rTestTag"', 'from' => 'home'])->assertStatus(303)->assertRedirect('/portal');

        $this->assertCount(1, $this->api->callsTo('POST', $path));
        $this->get('/portal')->assertSeeText('Your membership is kept. It renews as before.');
    }

    public function test_keep_membership_acts_in_place_redrawing_the_membership_card_and_saying_so(): void
    {
        $this->signInAsMember([], [['endsOn' => self::day('+20 days'), 'canceledAt' => A::MOMENT] + self::membershipAnswer('good')]);
        $path = '/api/v1/memberships/'.A::id('membershipgood').'/reactivate';
        $this->api->answer('POST', $path, 200, self::membershipAnswer('good'));

        $this->call('DELETE', '/portal/memberships/'.A::id('membershipgood').'/cancellation', ['etag' => '"rTestTag"', 'from' => 'home'], [], [], InPlace::pressed(ShowHome::STANDING, url('/portal')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal'));
        $this->drawAfresh();
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $html = (string) $this->get('/portal', InPlace::read(ShowHome::STANDING))->assertOk()->getContent();

        $standing = InPlace::part($html, ShowHome::STANDING);
        $this->assertStringContainsString('data-testid="standingWords"', $standing);
        $this->assertStringNotContainsString('data-testid="standingKeep"', $standing);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Your membership is kept. It renews as before.</div>', $html);
    }

    public function test_a_block_from_registering_is_said_at_the_top_with_the_day_it_ends(): void
    {
        $ends = CarbonImmutable::now('UTC')->startOfDay()->addDays(40);
        $this->signInAsMember(['registrationBlockedUntil' => $ends->format('Y-m-d\TH:i:s\Z')], [self::membershipAnswer('good')]);

        $this->get('/portal')->assertOk()->assertSeeInOrder(['data-testid="pageTitle"', 'data-testid="registrationBlocked"', 'You can&#039;t register for classes until '.$ends->format('l, F j').'. The classes you&#039;re registered for are still yours.', 'data-testid="calendar"'], false);
    }

    public function test_without_a_block_the_home_says_nothing_of_one(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);

        $this->get('/portal')->assertOk()->assertDontSee('data-testid="registrationBlocked"', false)->assertDontSee('register for classes until');
    }

    public function test_the_warning_for_a_missed_class_stands_first_in_to_finish_with_acknowledge(): void
    {
        $missed = CarbonImmutable::now('UTC')->startOfDay()->subDays(3);
        $this->signInAsMember(['emailConfirmed' => false, 'noShowWarning' => self::warning($missed->format('Y-m-d'))], [self::membershipAnswer('good')]);
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.A::id('missed'), 200, self::missedRegistration());

        $html = (string) $this->get('/portal')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#data-testid="toFinish".*?<li class="list-group-item" data-testid="noShowWarning">\s*<p class="mb-2">You missed Sample laser class on '.$missed->format('l, F j').'. Missing another can block you from registering.</p>\s*<form method="post" action="http://localhost/portal/noShows/'.A::id('missed').'/acknowledgment" data-mh-target="homeToFinish">.*?name="_method" value="PUT".*?Acknowledge</button>.*?data-testid="confirmEmail"#s', $html);
    }

    public function test_acknowledge_acts_in_place_redrawing_to_finish_without_the_warning_and_saying_so(): void
    {
        $this->signInAsMember([], [self::membershipAnswer('good')]);
        $path = '/api/v1/eventRegistrations/'.A::id('missed').'/acknowledgeNoShow';
        $this->api->answer('POST', $path, 200, self::missedRegistration());

        $this->put('/portal/noShows/'.A::id('missed').'/acknowledgment', ['etag' => '"rTestTag"'])->assertStatus(303)->assertRedirect('/portal');
        $this->get('/portal')->assertOk()->assertSee('data-testid="done">You acknowledged the missed class.</div>', false);
        $this->call('PUT', '/portal/noShows/'.A::id('missed').'/acknowledgment', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowHome::TO_FINISH, url('/portal')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url('/portal'));
        $html = (string) $this->get('/portal', InPlace::read(ShowHome::TO_FINISH))->assertOk()->getContent();

        $this->assertCount(2, $this->api->callsTo('POST', $path));
        $this->assertStringNotContainsString('data-testid="noShowWarning"', InPlace::part($html, ShowHome::TO_FINISH));
        $this->assertStringContainsString('data-mh-notice data-testid="done">You acknowledged the missed class.</div>', $html);
    }

    public function test_a_refused_acknowledge_is_drawn_in_the_warnings_item_in_the_servers_words(): void
    {
        $missed = CarbonImmutable::now('UTC')->startOfDay()->subDays(3);
        $this->signInAsMember(['noShowWarning' => self::warning($missed->format('Y-m-d'))], [self::membershipAnswer('good')]);
        $this->api->answer('POST', '/api/v1/eventRegistrations/'.A::id('missed').'/acknowledgeNoShow', 404, A::refusal('notFound', 'There is no such registration.'));
        $this->api->answer('GET', '/api/v1/eventRegistrations/'.A::id('missed'), 404, A::refusal('notFound', 'There is no such registration.'));

        $this->call('PUT', '/portal/noShows/'.A::id('missed').'/acknowledgment', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowHome::TO_FINISH, url('/portal')))->assertStatus(303)->assertRedirect('/portal');

        $html = (string) $this->get('/portal', InPlace::read(ShowHome::TO_FINISH))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-testid="toFinish".*?data-testid="noShowWarning".*?There is no such registration\..*?You missed Sample laser class.*?Acknowledge</button>#s', InPlace::part($html, ShowHome::TO_FINISH));
    }

    public function test_a_refused_record_is_shown_in_the_apis_words_and_nothing_is_kept(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 429, A::refusal('overLimit', 'Too many requests just now. Wait a minute.'));

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $response->assertSee('Too many requests just now. Wait a minute.')->assertSee('data-testid="refusal"', false);
        $response->assertDontSee('A developer\'s message the page never shows.');
        $response->assertDontSee('data-mh-keep', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/memberships'));
    }

    public function test_the_page_loads_the_portals_script_names_the_manifest_and_the_worker(): void
    {
        $this->signInAsMember();

        $html = (string) $this->get('/portal')->getContent();

        $this->assertMatchesRegularExpression('#<link rel="manifest" href="/portal/manifest\.webmanifest">#', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/portal\.js\?v=\d+" data-service-worker="/portal/serviceWorker\.js\?v=\d+" data-worker-scope="/portal" data-update-browser="/portal/updateBrowser" defer></script>#', $html);
    }

    public function test_the_bar_offers_the_home_and_the_account_menu_holds_the_persons_own_pages(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal/profile');

        $bar = self::barOf($response);
        $this->assertStringContainsString('<span class="nav-link-title">Home</span>', $bar);
        $this->assertStringNotContainsString('<span class="nav-link-title">Profile</span>', $bar, 'The profile is under the person\'s name, not along the bar.');
        self::assertAccountMenuOffers($response, 'Profile');
        self::assertAccountMenuOffers($response, 'Sign-in and security');
        $this->assertMatchesRegularExpression('#<span class="nav-link-title">Profile</span>.*<span class="nav-link-title">Sign-in and security</span>.*data-mh-sign-out#s', self::accountMenuOf($response));
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/portal/profile"\s+aria-current="page"\s*>#', self::accountMenuOf($response));
        $this->assertDoesNotMatchRegularExpression('#href="http://localhost/portal"\s+aria-current#', (string) $response->getContent());
    }

    public function test_the_duplicate_security_entry_is_gone_and_sign_in_and_security_is_the_one_way_in(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal');

        $response->assertDontSee('<span class="nav-link-title">Security</span>', false);
        $this->assertSame(1, substr_count((string) $response->getContent(), 'data-testid="signInAndSecurity"'));
        $this->assertStringContainsString('href="http://localhost/signInAndSecurity"', self::accountMenuOf($response));
    }

    public function test_a_member_who_may_search_the_directory_finds_no_directory_page_and_no_entry_in_the_menu(): void
    {
        $this->signInAsMember([], [], ['members.websiteDirectory.view']);

        $home = $this->get('/portal');

        $home->assertOk()->assertSee('<span class="nav-link-title">Documents</span>', false);
        $home->assertDontSee('<span class="nav-link-title">Directory</span>', false);
        $this->get('/portal/directory')->assertNotFound();
    }

    public function test_the_account_menu_names_the_person_and_their_sign_in_address(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample', 'signInAddress' => 'ada@example.org']);

        $menu = self::accountMenuOf($this->get('/portal/profile'));

        $this->assertStringContainsString('<span class="mh-account__name">Ada Sample</span>', $menu);
        $this->assertStringContainsString('<span class="mh-account__who-email">ada@example.org</span>', $menu);
        $this->assertStringContainsString('AS', $menu);
    }

    public function test_the_account_mark_draws_the_persons_picture_where_they_have_one_at_an_address_that_changes_with_it(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample'], token: ['hasPhoto' => true, 'photoKeptAt' => A::MOMENT]);

        $menu = self::accountMenuOf($this->get('/portal'));

        $this->assertMatchesRegularExpression('#<span class="mh-account__mark" aria-hidden="true">\s*<img class="mh-account__photo" src="http://localhost/portal/profile/photo\?v=[0-9a-f]{16}" alt="" width="34" height="34" data-testid="accountPhoto">\s*</span>#', $menu);
        $this->assertStringNotContainsString('>AS<', str_replace([' ', "\n"], '', $menu));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/tokens/current'), 'Who is calling is read once for the page, the picture with it.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/photo'), 'The page reads no picture: the browser asks for it.');
    }

    public function test_the_account_mark_draws_the_initials_where_the_person_has_no_picture(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample']);

        $menu = self::accountMenuOf($this->get('/portal'));

        $this->assertMatchesRegularExpression('#<span class="mh-account__mark" aria-hidden="true">\s*AS\s*</span>#', $menu);
        $this->assertStringNotContainsString('accountPhoto', $menu);
    }

    public function test_the_account_menu_names_the_person_from_who_is_calling_where_the_record_is_refused(): void
    {
        $this->signInHolding([]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId, 429, A::refusal('overLimit', 'Too many requests just now. Wait a minute.'));

        $menu = self::accountMenuOf($this->get('/portal'));

        $this->assertStringContainsString('<span class="mh-account__name">'.self::ACCOUNT_NAME.'</span>', $menu);
        $this->assertStringContainsString('data-mh-sign-out', $menu);
    }

    public function test_a_member_with_no_role_is_never_shown_the_switch_or_a_word_of_the_admin_pages(): void
    {
        $this->signInAsMember();

        $response = $this->get('/portal');

        self::assertPortalPage($response);
        $html = (string) $response->getContent();
        $this->assertStringNotContainsString('data-testid="areaSwitch', $html);
        $this->assertStringNotContainsString('/admin', $html);
        $this->assertStringNotContainsString('Admin', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/tokens/current'), 'Who is calling, with the keys the switch is drawn by, is asked for once a page.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/permissions'));
    }

    public function test_the_home_leaves_out_no_control_for_want_of_a_permission(): void
    {
        $this->assertControlsDisabledNotLeftOut('/portal', [], function (): void {
            $this->api->answer('GET', '/api/v1/people/'.$this->personId, 200, self::personAnswer($this->personId, [
                'memberships' => [['endsOn' => self::day('+20 days'), 'canceledAt' => A::MOMENT] + self::membershipAnswer('good')], ...self::agreementsIncluded([]),
            ]));
        }, ['utilitiesOrientation', 'utilitiesRoster']); // The Utilities card is not drawn where both its buttons are disabled (POR-22).
    }

    public function test_a_person_with_a_role_is_shown_the_switch_in_the_header_and_first_in_the_menu(): void
    {
        $this->signInAsMember([], [], [PermissionKey::MembersPersonIdentify->value, PermissionKey::MembersPersonListView->value]);

        $response = $this->get('/portal');

        $html = (string) $response->getContent();
        foreach (['areaSwitch', 'areaSwitchInMenu'] as $switch) {
            $this->assertMatchesRegularExpression('#<nav class="mh-switch" aria-label="Switch between the public pages and the admin pages" data-testid="'.$switch.'">\s*<a href="http://localhost/portal"\s+aria-current="true"\s*>Public</a>\s*<a href="http://localhost/admin"\s*>Admin</a>#', $html);
        }
        $this->assertMatchesRegularExpression('#data-testid="portalNavigation"[^>]*>\s*<div class="mh-menu__before">\s*<nav class="mh-switch"#', $html, 'On a phone the switch is the first thing in the menu\'s sheet.');
        $this->assertMatchesRegularExpression('#<div class="mh-header__actions">\s*<a class="mh-badge-button"[^>]*>.*?</a>\s*<nav class="mh-switch".*data-testid="accountMenu"#s', $html, 'On a wide screen the switch stands before the account menu, after the badge button, which only a phone shows.');
    }

    public function test_an_entry_whose_page_is_not_for_the_person_is_not_offered(): void
    {
        $this->app->afterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add(new PortalMenuEntry('For guardians', 'portal.security', 15, static fn (PortalPerson $person): bool => $person->children() !== []));
        });

        $this->signInAsMember();

        $this->assertStringNotContainsString('For guardians', (string) $this->get('/portal')->getContent());
    }

    public function test_a_group_of_the_bar_is_drawn_with_its_entries_and_a_group_of_one_is_that_entry_alone(): void
    {
        $this->app->afterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add((new PortalMenuEntry('Sessions', 'portal.security', 1))->in(PortalMenuPlace::Community));
            $menu->add((new PortalMenuEntry('Sign-in', 'portal.security.signIn', 0))->in(PortalMenuPlace::Community));
            $menu->add((new PortalMenuEntry('Password', 'portal.security.password', 10))->in(PortalMenuPlace::Membership));
        });
        $this->signInAsMember();

        $bar = self::barOf($this->get('/portal'));

        // The documents for members stand in the group of what members share, after the two added here.
        $this->assertMatchesRegularExpression('#<details class="mh-menu__group"\s*>\s*<summary>\s*<span class="mh-menu__heading">Community</span>.*<span class="nav-link-title">Sign-in</span>.*<span class="nav-link-title">Sessions</span>.*<span class="nav-link-title">Documents</span>.*</details>#s', $bar);
        $this->assertStringNotContainsString('mh-menu__heading">Membership', $bar, 'A group of one entry has no heading.');
        $this->assertMatchesRegularExpression('#<span class="nav-link-title">Home</span>.*<a class="nav-link" href="http://localhost/portal/security/password"\s*><span class="nav-link-title">Password</span>.*mh-menu__heading">Community#s', $bar);
    }

    public function test_an_entry_placed_in_the_account_menu_is_drawn_there_and_not_along_the_bar(): void
    {
        $this->app->afterResolving(PortalMenu::class, static function (PortalMenu $menu): void {
            $menu->add((new PortalMenuEntry('Preferences', 'portal.security.signIn', 20))->in(PortalMenuPlace::Account));
        });
        $this->signInAsMember();

        $response = $this->get('/portal');

        self::assertAccountMenuOffers($response, 'Preferences');
        $this->assertStringNotContainsString('Preferences', self::barOf($response));
        $this->assertMatchesRegularExpression('#Profile.*Preferences.*Sign-in and security#s', self::accountMenuOf($response));
    }

    public function test_the_cards_and_banners_later_packages_add_are_drawn_in_their_order(): void
    {
        View::addNamespace('portalTest', __DIR__.'/views');
        $this->app->afterResolving(PortalSlots::class, static function (PortalSlots $slots): void {
            $slots->addCard('portalTest::secondCard', 20);
            $slots->addCard('portalTest::firstCard', 10);
            $slots->addBanner('portalTest::banner', 10);
        });
        $this->signInAsMember();

        $html = (string) $this->get('/portal')->getContent();

        $this->assertMatchesRegularExpression('#data-testid="testBanner".*data-testid="standing".*data-testid="firstCard".*data-testid="secondCard"#s', $html);
    }

    /**
     * The warning for a missed class, as the person's record carries it.
     *
     * @param  string  $endsOn  The day the class ended, `Y-m-d`.
     * @return array<string, mixed>
     */
    private static function warning(string $endsOn): array
    {
        return ['registrationId' => A::id('missed'), 'event' => ['id' => A::id('missedEvent'), 'etag' => '"r664c4106d0a976bae60d87506291a428"', 'name' => 'Sample laser class'], 'endsOn' => $endsOn];
    }

    /**
     * The missed registration, acknowledged, as acknowledgeNoShow answers it.
     *
     * @return array<string, mixed>
     */
    private static function missedRegistration(): array
    {
        return [
            'id' => A::id('missed'),
            'etag' => '"r0789592fd6ea03f5e5a51a78924d078d"', 'event' => ['id' => A::id('missedEvent'), 'etag' => '"r664c4106d0a976bae60d87506291a428"', 'name' => 'Sample laser class'],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'eventStartsAt' => null, 'mayCancelUntil' => null, 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [],
            'noShow' => ['counts' => true, 'step' => 1, 'acknowledgedAt' => A::MOMENT, 'excusedAt' => null], 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => 'noShow', 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }
}
