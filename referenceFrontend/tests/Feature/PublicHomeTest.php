<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Purchases\KeptPurchase;
use App\Services\Purchases\PurchaseSessions;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The visitor's home: the organization's name as the API answers it, the headline block, the
 * announcements, the calendar at its centre as the server lists it, the card that leads members in, and
 * the way in, which lands on the member's home; the page may be kept for a minute at most. A person
 * signed in who opens it is sent on to the member's home, and nothing is asked of the API to do so. What
 * the calendar draws of each event is held by CalendarPagesTest.
 */
final class PublicHomeTest extends TestCase
{
    /** The scripted API: the organization, the calendar and the lists open to the public, which are none. */
    private ScriptedApi $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)
            ->always('GET', '/api/v1/eventCategories', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/announcements', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/events', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/areaBusyTimes', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null])
            ->always('GET', '/api/v1/mailingLists', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->app->instance(ApiTransport::class, $this->api);
    }

    public function test_while_a_check_is_asked_of_a_visitor_the_home_allows_its_host_and_loads_the_widget_mechanism(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, self::organization(true));
        $this->api->answer('GET', '/api/v1/checkoutState', 200, ['etag' => '"ref3f63c32fe386c53546ccce0936d578"', 'state' => 'challenged', 'challenge' => ['challengeId' => 'aChallengeId', 'parameters' => [
            'scriptUrl' => 'https://checks.example.net/api.js?render=explicit', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey',
        ]], 'pausedAt' => null, 'pauseCause' => null]);

        $asked = $this->get('/')->assertOk()->assertSee('assets/widgets.js', false)->assertSee('assets/challenge.js', false)->assertDontSee('data-mh-challenge=', false);
        $this->assertMatchesRegularExpression('#<body [^>]*data-mh-widgets[ >]#', (string) $asked->getContent(), 'The page says it can draw a widget in the dialog.');

        $policy = (string) $asked->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' https://checks.example.net;", $policy);
        $this->assertStringContainsString("frame-src 'self' https://checks.example.net;", $policy);
        $this->assertStringNotContainsString('unsafe', $policy);
    }

    public function test_while_no_check_is_asked_the_home_reads_nothing_more_and_its_policy_stays_strict(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, self::organization(false));

        $page = $this->get('/')->assertOk()->assertDontSee('assets/widgets.js', false)->assertDontSee('data-mh-widgets', false);

        $this->assertSame(ContentSecurityHeaders::POLICY, $page->headers->get('Content-Security-Policy'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/checkoutState'));
    }

    public function test_a_visitor_sees_the_organizations_logo_beside_the_name_and_nothing_more_is_read(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, A::organization('UTC', A::organizationLogo()));

        $page = $this->get('/')->assertOk();

        $page->assertSee('<img class="mh-header__logo" src="http://localhost/organization/logos/'.A::id('logo').'" alt="" width="320" height="80" data-testid="organizationLogo"><span class="mh-header__name">Sample organization</span></a>', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/organization'), 'The logo comes from the one read of the organization.');
    }

    /**
     * The organization as readOrganization answers it, with whether a check is asked of this caller.
     *
     * @param  bool  $checkAsked  Whether public checkout asks this caller a check.
     * @return array<string, mixed>
     */
    private static function organization(bool $checkAsked): array
    {
        return ['etag' => '"r241bd3c3163dd6cf116c447236749ed2"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => $checkAsked, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization'];
    }

    public function test_a_visitor_sees_the_organizations_name_the_empty_calendar_and_the_way_in_and_the_page_may_be_kept_a_minute(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"r241bd3c3163dd6cf116c447236749ed2"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<title>Home · Sample organization</title>', false);
        $response->assertSee('<span class="mh-header__name">Sample organization</span>', false);
        $response->assertSee('<h1 class="mh-hero__title" id="heroTitle">Sample organization</h1>', false);
        $response->assertSee('Classes and events, and the way in for members.');
        $response->assertSee('data-testid="calendar"', false);
        $this->assertSame([['readOrganization', 'listAnnouncements', 'listMailingLists', 'listEventCategories'], ['listEvents', 'listAreaBusyTimes']], $this->api->sentTogether, 'The page sends its reads in two rounds: the events and the busy times wait for the organization\'s zone, the rest go together with the organization.');
        $response->assertSee('Nothing is on the calendar yet.');
        $response->assertSee('data-testid="membersCard"', false);
        $response->assertSee('Members take classes at the member price.');
        $response->assertSee('<a class="btn mh-btn--soft btn-sm" href="http://localhost/signIn" data-testid="membersSignIn">Sign in</a>', false);
        $response->assertSee('<a class="btn mh-btn--soft btn-sm" href="http://localhost/join" data-testid="membersJoin">See membership</a>', false);
        $response->assertDontSee('Hear about new classes');
        $response->assertSee('<a class="btn btn-primary" href="http://localhost/signIn" data-testid="signInLink">Sign in</a>', false);
        $response->assertDontSee('returnTo', false);
        $response->assertDontSee('data-testid="signedIn"', false);
        $response->assertDontSee('Sign out');
        $response->assertDontSee('action="http://localhost/signOut"', false);
        $response->assertDontSee('data-testid="areaSwitch"', false);
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=60', (string) $response->headers->get('Cache-Control'), 'Fresh for a minute at most, now that it shows seats.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/organization'), 'The organization is read once.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/events'), 'The calendar is read once.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/mailingLists'), 'The lists open to the public are read once.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/checkoutState'), 'While no check is asked, how public checkout stands is not read.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/announcements'), 'The announcements are read once.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/areaBusyTimes'), 'The times areas are taken by private events, which the calendar\'s list draws (EVT-26), are read once.');
        $this->assertCount(6, $this->api->calls, 'Nothing else is asked.');
    }

    public function test_the_home_drawn_for_a_browser_that_keeps_a_joining_or_a_forms_old_input_is_private(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"r241bd3c3163dd6cf116c447236749ed2"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);

        $kept = $this->withSession([PurchaseSessions::SESSION => ['p1' => (new KeptPurchase('p1', 'aSecretNoBrowserHolds', false, 'visitor@example.org'))->toArray()]])->get('/');
        $typed = $this->withSession([PurchaseSessions::SESSION => [], '_old_input' => ['name' => 'Sample Child'], '_flash' => ['old' => ['_old_input'], 'new' => []]])->get('/');

        $this->assertSame('no-cache, private', $kept->headers->get('Cache-Control'), 'A page drawn while this browser keeps a joining is kept by no shared cache.');
        $this->assertSame('no-cache, private', $typed->headers->get('Cache-Control'), 'Nor one drawn while a form\'s old input is in the session, though it is let go as the page ends.');
    }

    public function test_the_menu_offers_the_home_the_classes_joining_and_donating_along_the_top_and_opens_on_a_phone_without_script(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"r241bd3c3163dd6cf116c447236749ed2"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);

        $html = (string) $this->get('/')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<nav class="mh-menu mh-menu--top" id="menu"\s+data-testid="publicNavigation"\s+aria-label="Pages">\s*<a class="nav-link" href="http://localhost"\s+aria-current="page"\s*><span class="nav-link-title">Home</span></a>\s*<a class="nav-link" href="http://localhost/classes"\s*><span class="nav-link-title">Classes</span></a>\s*<a class="nav-link" href="http://localhost/join"\s*><span class="nav-link-title">Join</span></a>\s*<a class="nav-link" href="http://localhost/donate"\s*><span class="nav-link-title">Donate</span></a>\s*</nav>#', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'), 'The home is the one entry marked.');
        $this->assertStringNotContainsString('Classes and events</span>', $html, 'The home covers classes and events.');
        $this->assertStringContainsString('<a class="mh-menu-button" href="#menu" aria-label="Show the menu">', $html);
        $this->assertStringContainsString('<a class="mh-header__brand" href="http://localhost"', $html);
    }

    public function test_where_the_organization_cannot_be_read_the_home_shows_the_systems_name(): void
    {
        $this->api->always('GET', '/api/v1/organization', 503, ['error' => ['code' => 'unavailable', 'message' => 'Later.', 'devMessage' => 'Down.', 'fields' => new \stdClass]]);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<h1 class="mh-hero__title" id="heroTitle">MakerHome</h1>', false);
        $response->assertSee('Nothing is on the calendar yet.');
    }

    public function test_a_calendar_filtered_to_nothing_offers_everything_again(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"r241bd3c3163dd6cf116c447236749ed2"', 'name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'checkoutChallengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'adminMessageSentAs' => 'organization']);

        $response = $this->get('/?show=classes');
        $this->assertSame('class', $this->api->callsTo('GET', '/api/v1/events')[0]['query']['type'], 'The chip is passed to the server.');

        $response->assertOk();
        $response->assertSee('No results.');
        $response->assertSee('Show everything');
        $response->assertDontSee('Nothing is on the calendar yet.');
    }

    public function test_a_signed_in_person_who_opens_the_home_is_sent_to_the_members_home_and_nothing_is_asked(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);

        $response = $this->get('/');

        $response->assertStatus(303)->assertRedirect('http://localhost/portal');
        $response->assertHeader('Cache-Control', 'no-cache, private');
        $this->assertSame([], $this->api->calls);
    }
}
