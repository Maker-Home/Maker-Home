<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\OrganizationTime;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * What every signed-in layout shares: the organization's name, read from the API once a page and never
 * written into a view (docs/design.md OPS-9), and the way to the portal's own sign-in security pages
 * (SEC-2, POR-16), where the server's security page is no longer reached from. And the admin layout's own
 * shell: the menu in its groups, the switch to the member's pages, the account menu, and the width word.
 */
final class LayoutTest extends AdminScreenTestCase
{
    /** The permissions of several screens, in several groups of the menu. */
    private const array MANY = [
        'members.person.identify', 'members.personList.view', 'members.membership.view', 'members.referral.view', 'members.plan.view', 'system.role.view', 'system.setting.view',
        'system.job.view', 'system.scheduledJob.view', 'system.logEntry.view', 'system.auditEntry.view', 'system.plugin.view', 'system.pluginFault.view', 'system.pluginSetting.view',
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The Roles page these tests draw counts each role's permissions by the catalogue's areas.
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
    }

    public function test_an_admin_page_names_the_organization_as_the_api_answers_it_read_once(): void
    {
        $this->signedIn();
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"rc1a2cc313300e91a493028103135ba1f"', 'name' => 'A Workshop Of Its Own', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/roles');

        self::assertAdminPage($page);
        $page->assertSee('<title>Roles · A Workshop Of Its Own</title>', false);
        $page->assertSee('data-testid="organizationName"><span class="mh-header__mark" aria-hidden="true"></span><span class="mh-header__name">A Workshop Of Its Own</span></a>', false);
        $page->assertSee('<a class="mh-header__brand" href="http://localhost/admin"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/organization'), 'The organization is read once for the page.');
    }

    public function test_an_admin_page_draws_the_organizations_logo_in_place_of_the_mark_beside_the_name_from_the_same_read(): void
    {
        $this->signedIn();
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC', A::organizationLogo()));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/roles')->assertOk();

        $page->assertSee('data-testid="organizationName"><img class="mh-header__logo" src="http://localhost/organization/logos/'.A::id('logo').'" alt="" width="320" height="80" data-testid="organizationLogo"><span class="mh-header__name">Sample organization</span></a>', false);
        $page->assertDontSee('mh-header__mark', false)->assertSee('<title>Roles · Sample organization</title>', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/organization'), 'The logo comes from the one read of the organization.');
    }

    public function test_a_load_over_the_rate_limit_keeps_the_kept_name_and_says_once_how_long_to_wait(): void
    {
        $this->signedIn();
        $this->api->respondWithHeaders('GET', '/api/v1/organization', 429, A::refusal('overLimit', 'Too many attempts. Please wait a moment and try again.'), ['Retry-After' => '42']);
        $this->api->respondWithHeaders('GET', '/api/v1/roles', 429, A::refusal('overLimit', 'Too many attempts. Please wait a moment and try again.'), ['Retry-After' => '17']);

        $page = $this->withSession([OrganizationTime::KEPT => ['name' => 'A Workshop Of Its Own', 'timeZone' => 'UTC']])->get('/admin/roles');

        $page->assertSee('<span class="mh-header__name">A Workshop Of Its Own</span>', false)->assertDontSee('<span class="mh-header__name">MakerHome</span>', false);
        $page->assertSee('data-testid="overLimit"', false)->assertSeeText('Too many requests. Wait 42 seconds and reload.');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="overLimit"'), 'The notice is said once.');
        $page->assertDontSeeText('Too many attempts. Please wait a moment and try again.');
    }

    public function test_an_answer_of_the_organization_is_kept_for_a_load_over_the_rate_limit(): void
    {
        $this->signedIn();
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $this->get('/admin/roles')->assertOk()->assertSessionHas(OrganizationTime::KEPT, ['name' => 'Sample organization', 'timeZone' => 'UTC']);
    }

    public function test_where_the_api_does_not_answer_the_name_the_page_names_the_system(): void
    {
        $this->signedIn();
        $this->api->respond('GET', '/api/v1/organization', 503, A::refusal('unavailable', 'Later.'));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $this->get('/admin/roles')->assertOk()->assertSee('<title>Roles · MakerHome</title>', false);
    }

    public function test_every_admin_page_leads_to_the_portals_security_pages_and_never_to_the_servers(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));
        $this->get('/admin/roles?cursor=next')->assertSee('href="http://localhost/sign-in-and-security"', false)->assertDontSee('returnTo=%2Fadmin', false);

        $toSecurity = $this->get('/sign-in-and-security?returnTo=%2Fadmin%2Froles%3Fcursor%3Dnext');

        $toSecurity->assertStatus(303);
        $this->assertSame('/portal/security/sign-in', $toSecurity->headers->get('Location'));
        foreach (['//elsewhere.example/admin', 'https://elsewhere.example/'] as $returnTo) {
            $this->assertSame('/portal/security/sign-in', $this->get('/sign-in-and-security?returnTo='.rawurlencode($returnTo))->headers->get('Location'), 'Whatever it is given, it leads to the frontend\'s own page.');
        }
        $this->get('/reauthentication/return')->assertNotFound();
        $this->get('/reauthentication/prove')->assertNotFound();
    }

    public function test_no_layout_writes_the_address_it_was_drawn_at_into_a_link(): void
    {
        $this->signedIn();
        $this->api->respond('GET', '/api/v1/organization', 200, ['etag' => '"r0bf4d75b48fa00316ea2f1f415309609"', 'name' => 'A Workshop', 'timeZone' => 'UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => [], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        foreach (['/nowhere/at/all?secret=aSecretInTheQuery' => 404, '/admin/roles?code=aSecretInTheQuery' => 200] as $url => $status) {
            $page = $this->get($url);

            $page->assertStatus($status)->assertSee('href="http://localhost/sign-in-and-security"', false);
            $this->assertStringNotContainsString('aSecretInTheQuery', (string) $page->getContent(), $url);
        }
    }

    public function test_the_group_that_holds_the_page_shown_is_open_and_the_rest_are_closed(): void
    {
        $this->signInHolding(self::MANY);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/roles');

        self::assertAdminPage($page);
        self::assertMenuGroup($page, 'Ops Settings', true);
        self::assertMenuGroup($page, 'People', null);
        self::assertMenuGroup($page, 'Sys Settings', false);
        self::assertMenuEntryIn($page, 'Roles', 'Ops Settings');
        self::assertMenuEntryIn($page, 'Home', null);
        $this->assertMatchesRegularExpression('/<a class="nav-link" href="http:\/\/localhost\/admin\/roles"\s+aria-current="page"\s*><span class="nav-link-title">Roles<\/span><\/a>/', (string) $page->getContent());
        $this->assertSame(1, preg_match_all('/<a class="nav-link"[^>]*aria-current="page"/', (string) $page->getContent()), 'One entry of the menu is the page shown.');
    }

    public function test_the_admin_who_holds_every_permission_is_drawn_the_menu_by_group_heading_and_label_with_programs_and_sessions_marked_first(): void
    {
        $this->signInHolding(array_map(static fn (PermissionKey $key): string => $key->value, PermissionKey::cases()));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $menu = HTMLDocument::createFromString((string) $this->get('/admin/roles')->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('[data-testid="adminNavigation"]');
        $this->assertInstanceOf(Element::class, $menu);
        $drawn = [];
        foreach ($menu->querySelectorAll('summary .mh-menu__heading, .nav-link-title') as $part) {
            $heading = $part->classList->contains('mh-menu__heading');
            $marked = ! $heading && $part->parentElement?->classList->contains('mh-menu__entry--marked') === true;
            $drawn[] = ($heading ? '# ' : '').trim((string) $part->textContent).($marked ? ' *' : '');
        }

        $this->assertSame([
            'Home', 'People',
            '# Access', 'Access record', 'Areas', 'Certifications', 'Closures', 'Tools', "Who's here",
            '# Communications', 'Announcements', 'Broadcasts', 'Directory sync', 'Mailing lists', 'Messages', 'Notifications',
            '# Financials', 'Billing', 'Billing switch', 'Disputes', 'Instructor pay', 'Invoices', 'Payment settings', 'Payments', 'Referrals', 'Reimbursements', 'Shadow billing',
            '# Programs', 'Programs *', 'Sessions *', 'Categories', 'Demand', 'No-shows', 'Reviews', 'Session settings',
            '# Reports', 'Audit trail', 'Reports', 'Violations',
            '# Ops Settings', 'Affiliations', 'Discount codes', 'Documents', 'Hardware', 'Plans', 'Profile fields', 'Roles', 'Settings', 'Store', 'Task lists', 'Tax rates', 'Units', 'Violation types',
            '# Sys Settings', 'Backups', 'Feedback', 'Jobs', 'Limits and blocks', 'Plugins', 'Search', 'System log', 'System status',
            '# Developer', 'API documentation', 'API keys', 'Apps', 'Frontend components', 'Personal access tokens', 'Plugin interfaces', 'Webhooks',
        ], $drawn, 'The home alone first; the groups by heading, Developer last; in a group the marked first, then by label (docs/design.md ADM-22).');
        $this->assertCount(2, $menu->querySelectorAll('.mh-menu__entry--marked'), 'Programs marks Programs and Sessions, and no other entry is marked.');
        $this->assertNull($menu->querySelector('[style]'), 'The mark is a class of the kit, never a style attribute.');
    }

    public function test_a_page_under_an_entry_opens_the_entrys_group(): void
    {
        $this->signInHolding(self::MANY);
        $this->api->respond('GET', '/api/v1/roles/'.A::id('role'), 404, A::refusal('notFound', 'There is no such role.'));

        $page = $this->get('/admin/roles/'.A::id('role'));

        self::assertMenuGroup($page, 'Ops Settings', true);
        self::assertMenuGroup($page, 'People', null);
    }

    public function test_for_a_person_with_one_narrow_permission_an_entry_not_theirs_is_disabled_with_no_link_and_theirs_is_a_link(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/roles');

        self::assertAdminPage($page);
        self::assertMenuDisables($page, 'People');
        self::assertMenuDisables($page, 'Settings');
        self::assertMenuEntryIn($page, 'Settings', 'Ops Settings');
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('/<a class="nav-link" href="http:\/\/localhost\/admin\/roles"\s+aria-current="page"\s*><span class="nav-link-title">Roles<\/span><\/a>/', $html);
        $this->assertMatchesRegularExpression('/<a class="nav-link" href="http:\/\/localhost\/admin"\s*><span class="nav-link-title">Home<\/span><\/a>/', $html, 'An entry that names no permission is a link.');
        $this->assertStringNotContainsString('href="http://localhost/admin/settings"', $html);
    }

    public function test_the_switch_leads_to_the_members_pages_and_marks_the_admin_side_in_the_header_and_first_in_the_menu(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $html = (string) $this->get('/admin/roles')->getContent();

        foreach (['areaSwitch', 'areaSwitchInMenu'] as $testid) {
            $this->assertMatchesRegularExpression('/<nav class="mh-switch" aria-label="Switch between the public pages and the admin pages" data-testid="'.$testid.'">\s*<a href="http:\/\/localhost\/portal" >Public<\/a>\s*<a href="http:\/\/localhost\/admin"  aria-current="true" >Admin<\/a>/', $html);
        }
        $menu = self::between($html, 'data-testid="adminNavigation"', '</nav>');
        $this->assertStringContainsString('data-testid="areaSwitchInMenu"', $menu, 'On a phone the switch is first in the menu\'s sheet.');
        $this->assertStringContainsString('<a class="mh-menu-button" href="#menu" aria-label="Show the menu">', $html, 'The phone\'s menu opens by a link, with script off.');
    }

    public function test_the_account_menu_names_the_person_as_the_api_answers_and_holds_their_own_pages(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/roles');

        $account = self::between((string) $page->getContent(), 'data-testid="accountMenu"', '</form>');
        $this->assertStringContainsString(self::ACCOUNT_NAME, $account);
        $this->assertStringContainsString(self::ACCOUNT_ADDRESS, $account);
        $this->assertMatchesRegularExpression('/<a class="nav-link" href="http:\/\/localhost\/portal\/profile"\s*><span class="nav-link-title">Profile<\/span><\/a>/', $account);
        $this->assertStringContainsString('data-testid="signInAndSecurity"', $account);
        $this->assertMatchesRegularExpression('/<form method="post" action="http:\/\/localhost\/sign-out" class="mh-account__out" data-mh-sign-out>\s*<input type="hidden" name="_token"/', $account);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/tokens/current'), 'Who is calling is read once for the page.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId), 'The frame never reads the person\'s record.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/permissions'), 'Nor their permissions.');
    }

    public function test_where_the_api_does_not_answer_who_is_calling_the_account_menu_says_signed_in(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 503, A::refusal('unavailable', 'Later.'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/roles');

        self::assertAdminPage($page);
        $page->assertSee('<span class="mh-account__name">Signed in</span>', false)->assertDontSee(self::ACCOUNT_NAME)->assertDontSee('Later.');
    }

    public function test_the_admin_frame_asks_who_is_calling_and_the_organization_and_nothing_else(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $this->get('/admin/roles')->assertOk();

        $this->assertSame(['/api/v1/tokens/current', '/api/v1/organization', '/api/v1/roles', '/api/v1/permissions'], array_column($this->api->calls, 'path'), 'The frame asks who is calling first and the organization with the page\'s first read; the page reads the roles and the catalogue it counts them by.');
    }

    public function test_the_member_frame_asks_who_is_calling_the_organization_and_their_open_payment_cases_for_the_banner_and_nothing_else(): void
    {
        $this->signInHolding([]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 200, ['etag' => '"r4de50c9fec1ae30d0e2b8c162346dd68"', 'signInAddress' => 'member@example.org', 'hasPassword' => true, 'minPasswordLength' => 12, 'suggestedPasswordLength' => 16, 'signInAddressChangeWaitsUntil' => null]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/secondFactors', 200, ['etag' => '"r3b6c3af503a0aa87100350cd00e492cf"', 'authenticators' => [], 'passkeys' => [], 'unusedRecoveryCodes' => 0, 'setUpDue' => false]);

        $this->get('/portal/security/sign-in')->assertOk();

        $this->assertSame(['/api/v1/tokens/current', '/api/v1/people/'.$this->personId.'/signInSecurity', '/api/v1/people/'.$this->personId.'/secondFactors', '/api/v1/organization', '/api/v1/people/'.$this->personId.'/recoveryCases'], array_column($this->api->calls, 'path'));
    }

    public function test_a_page_says_its_width_in_one_word_and_the_layout_writes_the_class(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->respond('GET', '/api/v1/roles', 200, A::list([]));

        $page = $this->get('/admin/roles');

        $page->assertSee('<body class="mh-area-admin" data-mh-layout="', false)->assertSee('<div class="mh-page">', false);
        $this->assertStringNotContainsString('container-fluid', self::between((string) $page->getContent(), '<header', '</header>'));
    }

    public function test_no_portal_page_no_page_under_the_dialog_and_no_list_pager_writes_the_address_it_was_drawn_at_into_a_link(): void
    {
        $this->signedIn();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/signInSecurity', 200, ['etag' => '"r4de50c9fec1ae30d0e2b8c162346dd68"', 'signInAddress' => 'member@example.org', 'hasPassword' => true, 'minPasswordLength' => 12, 'suggestedPasswordLength' => 16, 'signInAddressChangeWaitsUntil' => null]);
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/secondFactors', 200, ['etag' => '"r3b6c3af503a0aa87100350cd00e492cf"', 'authenticators' => [], 'passkeys' => [], 'unusedRecoveryCodes' => 0, 'setUpDue' => false]);

        $portal = $this->get('/portal/security/sign-in?code=aSecretInTheQuery')->assertOk();

        $this->assertStringNotContainsString('aSecretInTheQuery', (string) $portal->getContent(), 'The portal layout.');

        $this->api->respond('GET', '/api/v1/roles', 403, A::refusal('secondFactorNeeded', 'Your role\'s powers have lapsed.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, A::secondFactorAgain());
        $this->api->respond('GET', '/api/v1/roles', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => 'theNextPage']);

        $refused = $this->get('/admin/roles?code=aSecretInTheQuery')->assertStatus(403)->assertSee('data-testid="confirmDialog"', false)->assertSee('data-testid="refusal"', false);

        $this->assertStringNotContainsString('aSecretInTheQuery', (string) $refused->getContent(), 'The refusal and the dialog over it.');

        $listed = $this->get('/admin/roles?cursor=thisPage&code=aSecretInTheQuery')->assertOk()->assertSee('data-testid="nextPage"', false);

        $listed->assertSee('href="http://localhost/admin/roles?cursor=theNextPage"', false)->assertSee('href="http://localhost/admin/roles"', false);
        $this->assertStringNotContainsString('aSecretInTheQuery', (string) $listed->getContent(), 'The list\'s pager.');
    }

    public function test_a_browser_nobody_is_signed_in_through_is_sent_to_sign_in_first(): void
    {
        $this->get('/sign-in-and-security?returnTo=%2Fadmin')->assertRedirectContains('/sign-in?returnTo=');
    }

    /**
     * Sign a person in who may view roles, leaving the organization's answer to the test.
     */
    private function signedIn(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, A::currentToken($this->personId, $this->signInSessionId, ['system.role.view'], self::ACCOUNT_NAME, self::ACCOUNT_ADDRESS));
    }

    /**
     * The part of a page from a mark to the first end after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part starts.
     * @param  string  $to  What ends it.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page holds '.$from.'.');
        $end = strpos($html, $to, $start);
        self::assertNotFalse($end, 'The part ends with '.$to.'.');

        return substr($html, $start, $end - $start);
    }
}
