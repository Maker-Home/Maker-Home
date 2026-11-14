<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\ApiClient\ApiTransport;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The visitor's home: the organization's name as the API answers it, the calendar at its centre with
 * nothing on it, since no operation answers events yet, the card that leads members in, and the way in,
 * which lands on the member's home; the page may be kept. A person signed in who opens it is sent on to
 * the member's home, and nothing is asked of the API to do so.
 */
final class PublicHomeTest extends TestCase
{
    /** The scripted API: the organization, and nothing else. */
    private ScriptedApi $api;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new ScriptedApi;
        $this->app->instance(ApiTransport::class, $this->api);
    }

    public function test_a_visitor_sees_the_organizations_name_the_empty_calendar_and_the_way_in_and_the_page_may_be_kept(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, ['name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null]);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<title>Home · Sample organization</title>', false);
        $response->assertSee('<span class="mh-header__name">Sample organization</span>', false);
        $response->assertSee('<h1 class="page-title">Sample organization</h1>', false);
        $response->assertSee('data-testid="calendar"', false);
        $response->assertSee('Nothing is on the calendar yet.');
        $response->assertSee('data-testid="membersCard"', false);
        $response->assertSee('Members sign in to see their membership, their badge and their certifications.');
        $response->assertSee('<a class="btn btn-primary" href="http://localhost/signIn" data-testid="signInLink">Sign in</a>', false);
        $response->assertDontSee('returnTo', false);
        $response->assertDontSee('data-testid="signedIn"', false);
        $response->assertDontSee('Sign out');
        $response->assertDontSee('action="http://localhost/signOut"', false);
        $response->assertDontSee('data-testid="areaSwitch"', false);
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/organization'), 'The organization is read once.');
        $this->assertCount(1, $this->api->calls, 'Nothing else is asked.');
    }

    public function test_the_menu_offers_the_calendar_along_the_top_and_opens_on_a_phone_without_script(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, ['name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null]);

        $html = (string) $this->get('/')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<nav class="mh-menu mh-menu--top" id="menu"\s+data-testid="publicNavigation"\s+aria-label="Pages">\s*<a class="nav-link" href="http://localhost/events"\s*><span class="nav-link-title">Classes and events</span></a>\s*</nav>#', $html);
        $this->assertStringNotContainsString('aria-current="page"', $html, 'No entry is the home, which the brand leads to.');
        $this->assertStringContainsString('<a class="mh-menu-button" href="#menu" aria-label="Show the menu">', $html);
        $this->assertStringContainsString('<a class="mh-header__brand" href="http://localhost"', $html);
    }

    public function test_where_the_organization_cannot_be_read_the_home_shows_the_systems_name(): void
    {
        $this->api->always('GET', '/api/v1/organization', 503, ['error' => ['code' => 'unavailable', 'message' => 'Later.', 'devMessage' => 'Down.', 'fields' => new \stdClass]]);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<h1 class="page-title">MakerHome</h1>', false);
        $response->assertSee('Nothing is on the calendar yet.');
    }

    public function test_a_calendar_filtered_to_nothing_offers_everything_again(): void
    {
        $this->api->always('GET', '/api/v1/organization', 200, ['name' => 'Sample organization', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null]);

        $response = $this->get('/?show=classes');

        $response->assertOk();
        $response->assertSee('Nothing matches.');
        $response->assertSee('Show everything');
        $response->assertDontSee('Nothing is on the calendar yet.');
    }

    public function test_a_signed_in_person_who_opens_the_home_is_sent_to_the_members_home_and_nothing_is_asked(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);

        $response = $this->get('/');

        $response->assertStatus(303)->assertRedirect('http://localhost/portal');
        $response->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([], $this->api->calls);
    }
}
