<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Onboarding\ShowOnboarding;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Illuminate\Session\Store;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The first page of onboarding (docs/design.md MEM-22, POR-12), with the client faked: Orientation in the
 * home's Utilities card (POR-22), working for a person who may record an ID check, with Roster disabled for
 * one who teaches nothing, no entry of the menu, and the page's way back to Home; no card for a person who
 * may use neither; the page for one who may not, which calls nothing; a name's results in the two reads by the
 * filter, and the one read for a caller who may not view holdings; Waiting with More, which adds the next
 * page; and a scan, which goes to the person found or answers the server's words in the panel, keeping no
 * code. Each press is sent in place too, and the page read again holds its part with the new state.
 */
final class OnboardingTest extends PortalTestCase
{
    /** The first page. */
    private const string PAGE = '/portal/onboarding';

    /** The API's list of people. */
    private const string PEOPLE = '/api/v1/people';

    /** A code as the camera reads it from a member's badge. */
    private const string CODE = 'MHB1.Tq8Lr2TzKc6Nv4Yb9Jd3Hs5Fx7Gm1Pa0Ue.k3Vt9Rz2Qw6Ly8Nc4Bd1Hf5Xs7Jm0Gp';

    /** What a person who onboards holds: record an ID check, and view holdings. */
    private const array ONBOARDS = ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.identityCheck.create', 'certifications.certificationHolding.view'];

    /**
     * A person as the list of people answers them.
     *
     * @param  string  $word  The word their id is made from.
     * @param  string  $displayName  Their display name.
     * @param  ?string  $legalName  Their legal name; the display name where null.
     * @return array<string, mixed>
     */
    private static function row(string $word, string $displayName, ?string $legalName = null): array
    {
        return ['id' => A::id($word), 'etag' => '"rc8525bdf574a61a34fb2554cc8ca473d"', 'displayName' => $displayName, 'legalName' => $legalName ?? $displayName, 'createdAt' => '2030-01-15T15:00:00Z', 'standing' => 'good'];
    }

    public function test_orientation_in_the_homes_utilities_card_opens_the_page_which_is_no_entry_of_the_menu_and_leads_back_home(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PEOPLE, 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/queues', 200, A::list([]));

        $home = $this->get('/portal')->assertOk();

        $home->assertSee('data-testid="utilitiesCard"', false)->assertSeeTextInOrder(['Utilities', 'Orientation', 'Roster']);
        $home->assertSee('<a class="mh-icon-tile" href="http://localhost/portal/onboarding" data-testid="utilitiesOrientation">', false);
        $home->assertSee('<button type="button" class="mh-icon-tile" disabled title="For instructors" data-testid="utilitiesRoster">', false)
            ->assertSee('<span>Roster<span class="visually-hidden">,</span></span><span class="mh-icon-tile__words">For instructors</span></button>', false);
        $this->assertSame([], array_filter($this->api->callsTo('GET', '/api/v1/events'), static fn (array $call): bool => isset($call['query']['instructorId'])), 'Roster asks nothing for one who teaches nothing.');
        $this->assertStringNotContainsString('Onboarding', self::barOf($home));
        $this->get('/portal/offline')->assertDontSee('<span class="nav-link-title">Onboarding</span>', false);

        $page = $this->get(self::PAGE)->assertOk();
        $this->assertStringNotContainsString('aria-current="page"', self::barOf($page));
        $this->assertMatchesRegularExpression('#<a class="mh-page-header__back" href="http://localhost/portal">.*?</svg>\s*Home</a>#s', (string) $page->getContent());
    }

    public function test_the_homes_utilities_hold_only_the_badge_on_a_phone_for_a_person_who_may_use_neither_button(): void
    {
        $this->signInAsMember(permissions: ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'certifications.certificationHolding.view']);
        $this->api->fallback('GET', '/api/v1/queues', 200, A::list([]));

        $this->get('/portal')->assertOk()
            ->assertSee('<section class="mh-icon-tiles mh-icon-tiles--phone" aria-labelledby="utilitiesTitle" data-testid="utilitiesCard">', false)
            ->assertSee('data-testid="badgeTile"', false)
            ->assertDontSee('data-testid="utilitiesOrientation"', false)
            ->assertDontSee('data-testid="utilitiesRoster"', false);
    }

    public function test_without_the_permission_to_record_an_id_check_the_controls_are_disabled_and_nothing_is_called(): void
    {
        $this->signInAsMember(permissions: ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'certifications.certificationHolding.view']);

        $page = $this->get(self::PAGE.'?q=Sample');
        self::assertPortalPage($page);

        $page->assertSee('data-testid="onboardingNoPermission">'.NoPermission::WORDS.'</p>', false);
        $page->assertSee('data-testid="onboardingName" disabled>', false);
        self::assertControlDisabled($page, 'onboardingSearch');
        $this->assertStringContainsString('id="scanForm"', (string) $page->getContent(), 'Scan a code is offered: identifying a person by a code is a permission of its own, and this person holds it.');
        $page->assertDontSee('data-testid="onboardingWaitingCard"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PEOPLE), 'The page calls nothing.');
    }

    public function test_a_name_is_found_in_two_reads_with_those_who_hold_what_entering_requires_marked_onboarded(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PEOPLE, 200, A::list([self::row('newMember', 'Sam', 'Samuel Sample')]));
        $this->api->answer('GET', self::PEOPLE, 200, A::list([self::row('oldMember', 'Sample Done')]));
        $this->api->answer('GET', self::PEOPLE, 200, A::list([]));

        $page = $this->get(self::PAGE.'?q=Sam');
        self::assertPortalPage($page);

        $calls = $this->api->callsTo('GET', self::PEOPLE);
        $this->assertSame(['search' => 'Sam', 'holdsCertificationsToEnter' => 'false', 'limit' => '25'], $calls[0]['query']);
        $this->assertSame(['search' => 'Sam', 'holdsCertificationsToEnter' => 'true', 'limit' => '25'], $calls[1]['query']);
        $results = InPlace::part((string) $page->getContent(), ShowOnboarding::RESULTS);
        $this->assertMatchesRegularExpression('#data-testid="personName">Sam</span>\s*<span[^>]*data-testid="personLegalName">Samuel Sample</span>\s*<span[^>]*data-testid="personJoined">Joined January 15, 2030</span>\s*</span>\s*<a class="btn btn-outline-primary" href="http://localhost/portal/onboarding/'.A::id('newMember').'" data-testid="personOpen">Open#', $results);
        $this->assertMatchesRegularExpression('#Sample Done</span>\s*<span[^>]*data-testid="personJoined">[^<]+</span>\s*</span>\s*<span class="badge bg-success-lt" data-testid="personOnboarded">Onboarded</span>#', $results);
        $this->assertSame(1, substr_count($results, 'data-testid="personOnboarded"'));
        $this->assertSame(1, substr_count($results, 'data-testid="personLegalName"'), 'A legal name the same as the display name is not drawn again.');
    }

    public function test_where_no_certification_is_required_to_enter_nobody_is_marked_onboarded_and_waiting_says_why_it_is_empty(): void
    {
        $this->signInAsMember(permissions: [...self::ONBOARDS, 'certifications.certification.view']);
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([]));
        $this->api->answer('GET', self::PEOPLE, 200, A::list([self::row('newMember', 'Sam'), self::row('oldMember', 'Sample Done')]));

        $page = $this->get(self::PAGE.'?q=Sam')->assertOk();

        $this->assertSame(['requiredToEnter' => 'true', 'limit' => '1'], $this->api->callsTo('GET', '/api/v1/certifications')[0]['query']);
        $calls = $this->api->callsTo('GET', self::PEOPLE);
        $this->assertCount(1, $calls, 'One read of the names, and Waiting is not read.');
        $this->assertSame(['search' => 'Sam', 'limit' => '25'], $calls[0]['query']);
        $page->assertDontSee('data-testid="personOnboarded"', false)
            ->assertSee('data-testid="nobodyWaiting">', false)
            ->assertSee(ShowOnboarding::NONE_REQUIRED)->assertDontSee(ShowOnboarding::NOBODY_WAITING);
    }

    public function test_a_name_nobody_has_says_nobody_found(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PEOPLE, 200, A::list([]));

        $this->get(self::PAGE.'?q=Nobody')->assertOk()->assertSee('Nobody found.')->assertSee('Nobody is waiting.');
    }

    public function test_without_the_permission_to_view_holdings_a_name_is_read_once_and_waiting_says_why_it_is_not_drawn(): void
    {
        $this->signInAsMember(permissions: ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.identityCheck.create']);
        $this->api->answer('GET', self::PEOPLE, 200, A::list([self::row('newMember', 'Sam')]));

        $page = $this->get(self::PAGE.'?q=Sam')->assertOk();

        $calls = $this->api->callsTo('GET', self::PEOPLE);
        $this->assertCount(1, $calls);
        $this->assertSame(['search' => 'Sam', 'limit' => '25'], $calls[0]['query']);
        $page->assertSee('data-testid="personName">Sam</span>', false)->assertDontSee('data-testid="personOnboarded"', false);
        $page->assertSee('data-testid="waitingWithheld">'.NoPermission::WORDS.'</p>', false);
    }

    public function test_waiting_lists_the_newest_in_good_standing_and_more_adds_the_next_page_under_them(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PEOPLE, 200, A::list([self::row('first', 'First Waiting')], 'cursorTwo'));

        $page = $this->get(self::PAGE)->assertOk();

        $this->assertSame(['standing' => 'good', 'holdsCertificationsToEnter' => 'false', 'sort' => '-createdAt', 'limit' => '25'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $more = 'http://localhost/portal/onboarding?after%5B0%5D=cursorTwo';
        $page->assertSee('href="'.$more.'" data-mh-target="'.ShowOnboarding::WAITING.'" data-testid="waitingMore">More</a>', false);

        $this->api->answer('GET', self::PEOPLE, 200, A::list([self::row('second', 'Second Waiting')]));
        $html = (string) $this->get($more, InPlace::read(ShowOnboarding::WAITING))->assertOk()->getContent();

        $calls = $this->api->callsTo('GET', self::PEOPLE);
        $this->assertSame('cursorTwo', $calls[2]['query']['cursor'] ?? null, 'The next page is read by its cursor.');
        $waiting = InPlace::part($html, ShowOnboarding::WAITING);
        $this->assertStringContainsString('First Waiting', $waiting);
        $this->assertStringContainsString('Second Waiting', $waiting);
        $this->assertLessThan(strpos($waiting, 'Second Waiting'), strpos($waiting, 'First Waiting'));
        $this->assertStringNotContainsString('data-testid="waitingMore"', $waiting, 'The last page draws no More.');
    }

    public function test_the_name_sent_in_place_redraws_the_results(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PEOPLE, 200, A::list([self::row('newMember', 'Sam')]));

        $html = (string) $this->get(self::PAGE.'?q=Sam', InPlace::read(ShowOnboarding::RESULTS))->assertOk()->getContent();

        $this->assertStringContainsString('<form method="get" action="http://localhost/portal/onboarding" role="search" aria-label="Find a person" class="mb-3" data-mh-target="'.ShowOnboarding::RESULTS.'">', $html);
        $this->assertStringContainsString('data-testid="personName">Sam</span>', InPlace::part($html, ShowOnboarding::RESULTS));
    }

    public function test_a_scan_that_finds_a_person_goes_to_their_page_and_keeps_no_code(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('POST', '/api/v1/people/identify', 200, self::row('newMember', 'Sam'));

        $this->call('POST', self::PAGE.'/scan', ['credential' => self::CODE], [], [], InPlace::pressed(ShowOnboarding::SCAN, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/portal/onboarding/'.A::id('newMember'));

        $this->assertSame(['code' => self::CODE], $this->api->callsTo('POST', '/api/v1/people/identify')[0]['body']);
        $this->assertStringNotContainsString(self::CODE, (string) json_encode($this->app->make(Store::class)->all()), 'The code is kept nowhere in the session.');
    }

    public function test_a_scan_refused_draws_the_servers_words_in_the_panel_in_place_and_keeps_no_code(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('POST', '/api/v1/people/identify', 422, ['error' => A::refusal('credentialNotAccepted', 'This code is not known.')['error'] + ['reason' => 'credentialUnknown']]);

        $this->call('POST', self::PAGE.'/scan', ['credential' => self::CODE], [], [], InPlace::pressed(ShowOnboarding::SCAN, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/portal/onboarding');
        $this->api->answer('GET', self::PEOPLE, 200, A::list([]));
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboarding::SCAN))->assertOk()->getContent();

        $panel = InPlace::part($html, ShowOnboarding::SCAN);
        $this->assertMatchesRegularExpression('#class="mh-scan__answer mh-scan__answer--refused" role="status" data-testid="scanPanelAnswer">.*Not accepted:</span> This code is not known\.#s', $panel);
        $this->assertStringContainsString('<form method="post" action="http://localhost/portal/onboarding/scan" id="scanForm" hidden data-mh-target="'.ShowOnboarding::SCAN.'">', $html);
        $this->assertStringNotContainsString(self::CODE, $html);
        $this->assertStringNotContainsString(self::CODE, (string) json_encode($this->app->make(Store::class)->all()));
    }
}
