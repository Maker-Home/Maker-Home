<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Enums\EnvironmentName;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;

/**
 * The admin's home in three bands (docs/design.md QUE-1, D262, R582): the shortcuts, each working
 * with its permission and disabled without it; under Needs Attention a card for each thing that waits and nothing for what does not; the
 * numbers to watch with what each means; the four calls it makes at most; and the menu, which offers
 * what the API says the person may do and draws the rest disabled.
 */
final class HomeTest extends AdminTestCase
{
    public function test_with_every_permission_the_home_makes_exactly_the_four_calls_and_the_development_bar_lists_four(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->holding(...PermissionKey::cases());
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/metrics', 200, self::page([]));

        $html = (string) $this->get('/admin')->assertOk()->getContent();

        $asked = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls);
        sort($asked);
        $this->assertSame(['GET /api/v1/metrics', 'GET /api/v1/organization', 'GET /api/v1/queues', 'GET /api/v1/tokens/current'], $asked);
        $this->assertSame(4, substr_count($html, 'data-testid="devBarCall"'), 'The development bar lists the same four.');
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/queues')[0]['query']);
        $this->assertSame('membersInGoodStanding,membersInGrace', $this->api->callsTo('GET', '/api/v1/metrics')[0]['query']['key'] ?? null);
    }

    public function test_without_the_permission_to_see_metrics_the_home_makes_three_calls_and_draws_no_numbers(): void
    {
        $this->holding(PermissionKey::MembersMembershipList, PermissionKey::MembersPersonList);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        $this->assertCount(3, $this->api->calls);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/metrics'));
        $response->assertDontSee('data-testid="numbers"', false)->assertDontSee('Numbers to watch');
    }

    public function test_the_metrics_are_not_asked_where_the_person_holds_no_tile_s_permission(): void
    {
        $this->holding(PermissionKey::ReportsMetricView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertDontSee('Numbers to watch');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/metrics'));
    }

    public function test_a_shortcut_works_with_its_permission_and_is_drawn_disabled_without_it(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $document = HTMLDocument::createFromString((string) $this->get('/admin')->assertOk()->getContent(), LIBXML_NOERROR);

        $find = $document->querySelector('[data-testid="shortcuts"] [data-testid="shortcut-admin.people.index"]');
        $this->assertNotNull($find);
        $this->assertSame('a', strtolower($find->tagName));
        $this->assertSame('http://localhost/admin/people', $find->getAttribute('href'));
        $add = $document->querySelector('[data-testid="shortcuts"] [data-testid="shortcut-admin.people.create"]');
        $this->assertNotNull($add);
        $this->assertSame('button', strtolower($add->tagName));
        $this->assertTrue($add->hasAttribute('disabled'));
        $this->assertSame(NoPermission::WORDS, $add->getAttribute('title'));
        $this->assertStringContainsString('Add a person', (string) $add->textContent);
    }

    public function test_add_a_person_and_add_an_event_open_their_forms_in_a_modal_as_their_lists_do(): void
    {
        $this->holding(PermissionKey::MembersPersonCreate, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $document = HTMLDocument::createFromString((string) $this->get('/admin')->assertOk()->getContent(), LIBXML_NOERROR);

        foreach (['admin.people.create' => 'http://localhost/admin/people/new', 'admin.events.new' => 'http://localhost/admin/events/new'] as $route => $address) {
            $link = $document->querySelector('[data-testid="shortcuts"] a[data-testid="shortcut-'.$route.'"]');
            $this->assertNotNull($link, $route.' is a link.');
            $this->assertSame($address, $link->getAttribute('href'));
            $this->assertTrue($link->hasAttribute('data-mh-modal') && $link->hasAttribute('data-mh-page'), $route.' opens in a modal, and its save goes where the form sends it.');
        }
        $find = $document->querySelector('[data-testid="shortcuts"] [data-testid="shortcut-admin.people.index"]');
        $this->assertFalse($find === null || $find->hasAttribute('data-mh-modal'), 'A shortcut to a list leads to it.');
    }

    public function test_today_s_classes_carries_the_organization_s_day(): void
    {
        // Late in the evening in the organization's zone, when it is already tomorrow in UTC.
        $this->travelTo(CarbonImmutable::parse('today 23:30', self::ZONE));
        $this->holding(PermissionKey::EventsEventViewAll, PermissionKey::EventsEventManage);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $today = CarbonImmutable::now(self::ZONE)->format('Y-m-d');

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('href="http://localhost/admin/events?from='.$today.'&amp;until='.$today.'"', false);
        $response->assertSee('href="http://localhost/admin/events/new"', false);
        $response->assertSee('data-testid="homeLine">'.CarbonImmutable::now(self::ZONE)->format('l').'. Nothing needs attention.', false);
    }

    public function test_a_queue_with_nothing_draws_no_card_and_with_no_card_there_is_no_heading(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([['key' => 'guardianMissing', 'count' => 0, 'oldestSince' => null]]));

        $response = $this->get('/admin')->assertOk();

        $response->assertDontSee('data-testid="needsAttention"', false)->assertDontSee('id="needsTitle"', false)->assertSee('Nothing needs attention.');
        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($response);
    }

    public function test_each_queue_that_holds_something_is_a_card_with_its_count_title_and_when_its_oldest_began(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([
            ['key' => 'guardianMissing', 'count' => 1, 'oldestSince' => self::at('-6 days')],
            ['key' => 'unreachable', 'count' => 0, 'oldestSince' => null],
            ['key' => 'paymentsToRecover', 'count' => 3, 'oldestSince' => self::at('-2 hours')],
        ]));

        $response = $this->get('/admin')->assertOk();
        $html = (string) $response->getContent();

        $response->assertSee('2 things need attention.');
        $this->assertStringContainsString('<h2 class="h3 mb-3" id="needsTitle">Needs Attention <span class="badge bg-warning-lt ms-1" data-testid="needCount">2</span></h2>', $html);
        $response->assertSeeInOrder(['data-testid="need-guardianMissing"', 'href="http://localhost/admin/queues/guardianMissing"', 'Member under 18 has no guardian', '1', 'From 6 days ago',
            'data-testid="need-paymentsToRecover"', 'Payments failed', '3', 'The oldest is from 2 hours ago'], false);
        $response->assertDontSee('data-testid="need-unreachable"', false);
        self::assertNothingInline($response);
    }

    public function test_a_queue_key_this_frontend_does_not_know_is_a_card_that_leads_nowhere(): void
    {
        $this->holding();
        $this->api->answerWithAValueAdded('GET', '/api/v1/queues', 200, self::page([
            ['key' => 'laterQueue', 'count' => 4, 'oldestSince' => null],
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="need-laterQueue"', false)->assertSee('Later queue');
        $this->assertStringNotContainsString('<a', self::part((string) $response->getContent(), 'need-laterQueue'));
    }

    public function test_the_set_up_card_needs_the_permission_and_a_detail_not_set(): void
    {
        $this->holding(PermissionKey::SystemSettingView);
        $this->api->always('GET', '/api/v1/organization', 200, ['name' => 'Organization name', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => ['name', 'currency'], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed']);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['Needs Attention', 'data-testid="need-setUp"', 'href="http://localhost/admin/settings/organizationName"', 'Organization details are not set', '2', 'Name, Currency'], false);
        $response->assertSee('1 thing needs attention.');
        $this->assertSame([], array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/settings')), 'No setting is read.');
    }

    public function test_without_the_permission_to_see_the_settings_there_is_no_set_up_card(): void
    {
        $this->holding();
        $this->api->always('GET', '/api/v1/organization', 200, ['name' => 'Organization name', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => ['timeZone'], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed']);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertDontSee('data-testid="need-setUp"', false)->assertSee('Nothing needs attention.');
    }

    public function test_one_detail_not_set_is_named_in_the_singular(): void
    {
        $this->holding(PermissionKey::SystemSettingView);
        $this->api->always('GET', '/api/v1/organization', 200, ['name' => 'Organization name', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'ageBands' => [0, 16, 18], 'notSet' => ['timeZone'], 'waitlistMode' => 'everyone', 'calendarFeedAddress' => 'https://server.example.org/api/v1/calendarFeed']);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertSeeInOrder(['href="http://localhost/admin/settings/organizationTimeZone"', 'Organization detail is not set', 'Time zone'], false);
    }

    public function test_a_refusal_of_the_queues_is_shown_in_its_band(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 429, self::refusal('overLimit', 'Too many calls just now. Wait a minute.'));

        $this->get('/admin')->assertStatus(429)->assertSeeInOrder(['Needs Attention', 'Too many calls just now. Wait a minute.'])->assertDontSee('A developer message');
    }

    public function test_a_refusal_of_the_queues_for_want_of_a_permission_draws_no_band(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 403, self::refusal('permissionMissing', 'You may not do that.'));

        $this->get('/admin')->assertOk()->assertDontSee('data-testid="needsAttention"', false)->assertDontSee('You may not do that.')->assertSee('Nothing needs attention.');
    }

    public function test_each_number_given_is_a_tile_with_its_second_line_and_what_it_means(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/metrics', 200, self::page([
            self::metric('membersInGoodStanding', 'Members in good standing', 'People whose standing is good now.', 1412),
            self::metric('membersInGrace', 'Members in their grace period', 'People in grace now.', 6),
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['Numbers to watch', 'data-testid="number-membersInGoodStanding"', 'href="http://localhost/admin/people?standing=good"', 'Members in good standing', '1,412', '6 more are in their grace period'], false);
        $response->assertDontSee('data-testid="number-membersInGrace"', false);
        $response->assertSeeInOrder(['What these numbers mean', 'Members in good standing', 'People whose standing is good now.', 'Members in their grace period', 'People in grace now.']);
        self::assertNothingInline($response);
    }

    public function test_a_number_that_stopped_at_its_ceiling_reads_more_than_and_a_tile_whose_metric_is_not_given_is_not_drawn(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/metrics', 200, self::page([
            self::metric('membersInGoodStanding', 'Members in good standing', 'People whose standing is good now.', 10000, true),
        ]));
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/metrics', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertSee('More than 10,000')->assertDontSee('grace period');
        $this->get('/admin')->assertOk()->assertDontSee('data-testid="number-membersInGoodStanding"', false)->assertDontSee('Numbers to watch');
    }

    public function test_a_refusal_of_the_metrics_is_shown_in_its_band(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/metrics', 503, self::refusal('unavailable', 'The member system is busy. Try again soon.'));

        $this->get('/admin')->assertOk()->assertSeeInOrder(['Numbers to watch', 'The member system is busy. Try again soon.']);
    }

    public function test_the_bands_stand_in_their_order(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipList, PermissionKey::MembersPersonList);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([['key' => 'systemFaults', 'count' => 2, 'oldestSince' => self::at('-1 day')]]));
        $this->api->answer('GET', '/api/v1/metrics', 200, self::page([self::metric('membersInGoodStanding', 'Members in good standing', 'People whose standing is good now.', 3)]));

        $this->get('/admin')->assertOk()->assertSeeInOrder(['data-testid="shortcuts"', 'data-testid="needsAttention"', 'System faults', 'data-testid="numbers"'], false);
    }

    public function test_the_menu_offers_each_section_to_a_person_the_api_says_may_use_it_and_draws_the_rest_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPlanView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/admin/people"\s*><span class="nav-link-title">People</span></a>#', $html);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="[^"]+"\s*><span class="nav-link-title">Plans</span></a>#', $html);
        $this->assertStringContainsString('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Roles</span>', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/tokens/current'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/permissions'));
    }

    public function test_a_person_the_api_holds_nothing_for_is_drawn_every_entry_disabled_but_those_for_everyone_and_their_own_pages_under_their_name(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/admin"\s+aria-current="page"\s*><span class="nav-link-title">Home</span></a>#', $html);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="[^"]+"\s*><span class="nav-link-title">API documentation</span></a>#', $html, 'The API documentation is open to everyone signed in.');
        foreach (['People', 'Class demand', 'Settings'] as $label) {
            $this->assertStringContainsString('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">'.$label.'</span>', $html);
        }
        $this->assertStringNotContainsString('<span class="nav-link-title">Sign-in sessions</span>', $html, 'Their own sessions are not an admin screen.');
        $account = self::part($html, 'accountMenu');
        $this->assertStringContainsString('<span class="nav-link-title">Profile</span>', $account);
        $this->assertStringContainsString('<span class="nav-link-title">Sign-in and security</span>', $account, 'Every signed-in person manages their own sign-in, from the account menu.');
        $this->assertStringNotContainsString('data-testid="areaSwitch', $html, 'With nothing on the admin side, there is no switch.');
    }

    public function test_a_member_who_holds_only_what_their_standing_gives_is_shown_no_switch(): void
    {
        $this->holding(PermissionKey::MembersDirectorySearch);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertStringNotContainsString('data-testid="areaSwitch', $html, 'Searching the directory is held by standing, not given by a role.');
    }

    public function test_the_menu_of_a_person_offered_many_screens_is_in_groups_with_the_homes_group_open(): void
    {
        $this->holding(
            PermissionKey::MembersPersonList, PermissionKey::MembersMembershipList, PermissionKey::MembersPlanView,
            PermissionKey::SystemRoleView, PermissionKey::SystemQueueManage, PermissionKey::SystemClientView, PermissionKey::SystemJobView,
            PermissionKey::SystemLogView, PermissionKey::SystemAuditView, PermissionKey::SystemPluginView,
        );
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        // The home's cards for the plugins and the failed jobs, which two of these permissions draw.
        $this->api->answer('GET', '/api/v1/plugins', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/jobQueueItems', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        AdminScreenTestCase::assertMenuGroup($response, 'People', null);
        AdminScreenTestCase::assertMenuGroup($response, 'Ops Settings', false);
        AdminScreenTestCase::assertMenuGroup($response, 'Sys Settings', false);
        AdminScreenTestCase::assertMenuGroup($response, 'Reports', false);
        AdminScreenTestCase::assertMenuEntryIn($response, 'Home', null);
        AdminScreenTestCase::assertMenuEntryIn($response, 'People', null);
        AdminScreenTestCase::assertMenuEntryIn($response, 'Plans', 'Ops Settings');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Roles', 'Ops Settings');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Needs Attention lists', 'Ops Settings');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Audit trail', 'Reports');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Plugins', 'Sys Settings');
        $response->assertSee('data-testid="areaSwitch"', false);
    }

    public function test_when_the_api_will_not_say_who_the_person_is_every_entry_that_asks_a_permission_is_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->always('GET', '/api/v1/tokens/current', 403, self::refusal('permissionMissing', 'You may not do that.'));
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->assertOk()->getContent();

        $this->assertStringContainsString('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">People</span>', $html);
        $this->assertStringNotContainsString('href="http://localhost/admin/people"', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/permissions'));
    }

    /**
     * A metric as listMetrics answers it: a count of now.
     *
     * @param  string  $key  Its key.
     * @param  string  $name  Its name.
     * @param  string  $definition  What it counts.
     * @param  int  $value  The count.
     * @param  bool  $valueIsMore  Whether the counting stopped at its ceiling.
     * @return array<string, mixed>
     */
    private static function metric(string $key, string $name, string $definition, int $value, bool $valueIsMore = false): array
    {
        return ['key' => $key, 'name' => $name, 'definition' => $definition, 'unit' => 'count', 'value' => $value, 'currency' => null, 'total' => null, 'previousValue' => null, 'from' => null, 'until' => null, 'valueIsMore' => $valueIsMore];
    }

    /**
     * The markup of the element that carries a test id, whole.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The element's test id.
     */
    private static function part(string $html, string $testid): string
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $element = $document->querySelector('[data-testid="'.$testid.'"]');
        self::assertNotNull($element, 'The page has '.$testid.'.');

        return $element->innerHTML;
    }
}
