<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Enums\EnvironmentName;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Home\Changelog;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The admin's home in four bands (docs/design.md QUE-1, D262, R582): the shortcuts, each working
 * with its permission and disabled without it; under Needs Attention a card for each thing that waits and nothing for what does not; the
 * numbers to watch; What's new, read from its one file; the four calls it makes at most; and the menu, which offers
 * what the API says the person may do and draws the rest disabled.
 */
final class HomeTest extends AdminTestCase
{
    public function test_with_every_permission_the_home_makes_exactly_the_four_calls_and_the_development_bar_lists_four(): void
    {
        $this->app->instance(EnvironmentName::class, EnvironmentName::Local);
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([]));

        $html = (string) $this->get('/admin')->assertOk()->getContent();

        $asked = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls);
        sort($asked);
        $this->assertSame(['GET /api/v1/metrics', 'GET /api/v1/organization', 'GET /api/v1/taskLists', 'GET /api/v1/tokens/current'], $asked);
        $this->assertSame(4, substr_count($html, 'data-testid="devBarCall"'), 'The development bar lists the same four.');
        $this->assertSame(['limit' => '200'], $this->api->callsTo('GET', '/api/v1/taskLists')[0]['query']);
        $this->assertSame('membersInGoodStanding,membersInGrace,paymentsCollected,seatsFilled', $this->api->callsTo('GET', '/api/v1/metrics')[0]['query']['key'] ?? null, 'Each key is asked once, the seats filled and the payments collected among them though their second lines are their own.');
    }

    public function test_without_the_permission_to_see_metrics_the_home_makes_three_calls_and_draws_no_numbers(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        $this->assertCount(3, $this->api->calls);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/metrics'));
        $response->assertDontSee('data-testid="numbers"', false)->assertDontSee('Numbers to watch');
    }

    public function test_the_metrics_are_not_asked_where_the_person_holds_no_tile_s_permission(): void
    {
        $this->holding(PermissionKey::ReportsMetricView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertDontSee('Numbers to watch');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/metrics'));
    }

    public function test_a_shortcut_works_with_its_permission_and_is_drawn_disabled_without_it_and_none_searches_the_roll(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $document = HTMLDocument::createFromString((string) $this->get('/admin')->assertOk()->getContent(), LIBXML_NOERROR);

        $today = $document->querySelector('[data-testid="shortcuts"] [data-testid="shortcut-admin.sessions.index"]');
        $this->assertNotNull($today);
        $this->assertSame('a', strtolower($today->tagName));
        $this->assertNull($document->querySelector('[data-testid="shortcuts"] [data-testid="shortcut-admin.people.index"]'), 'The header\'s search is the search of the roll.');
        $add = $document->querySelector('[data-testid="shortcuts"] [data-testid="shortcut-admin.people.create"]');
        $this->assertNotNull($add);
        $this->assertSame('button', strtolower($add->tagName));
        $this->assertTrue($add->hasAttribute('disabled'));
        $this->assertSame(NoPermission::WORDS, $add->getAttribute('title'));
        $this->assertStringContainsString('Add a person', (string) $add->textContent);
    }

    public function test_add_a_person_leads_to_its_page_and_add_an_event_opens_its_form_in_a_modal_as_their_lists_do(): void
    {
        $this->holding(PermissionKey::MembersPersonCreate, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $document = HTMLDocument::createFromString((string) $this->get('/admin')->assertOk()->getContent(), LIBXML_NOERROR);

        $person = $document->querySelector('[data-testid="shortcuts"] a[data-testid="shortcut-admin.people.create"]');
        $this->assertSame('http://localhost/admin/people/new', $person?->getAttribute('href'));
        $this->assertFalse($person->hasAttribute('data-mh-modal') || $person->hasAttribute('data-mh-page'), 'A new person is made on a page of its own, which the link leads to.');
        $session = $document->querySelector('[data-testid="shortcuts"] a[data-testid="shortcut-admin.sessions.new"]');
        $this->assertSame('http://localhost/admin/sessions/new', $session?->getAttribute('href'));
        $this->assertFalse($session->hasAttribute('data-mh-modal') || $session->hasAttribute('data-mh-page'), 'A new session is made on a page of its own, which the link leads to.');
        $today = $document->querySelector('[data-testid="shortcuts"] [data-testid="shortcut-admin.sessions.index"]');
        $this->assertFalse($today === null || $today->hasAttribute('data-mh-modal'), 'A shortcut to a list leads to it.');
    }

    public function test_today_s_classes_carries_the_organization_s_day(): void
    {
        // Late in the evening in the organization's zone, when it is already tomorrow in UTC.
        $this->travelTo(CarbonImmutable::parse('today 23:30', self::ZONE));
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $today = CarbonImmutable::now(self::ZONE)->format('Y-m-d');

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('href="http://localhost/admin/sessions?from='.$today.'&amp;until='.$today.'"', false);
        $response->assertSee('href="http://localhost/admin/sessions/new"', false);
        $response->assertSee('data-testid="homeLine">'.CarbonImmutable::now(self::ZONE)->format('l').'. Nothing needs attention.', false);
    }

    public function test_a_task_list_with_nothing_draws_no_card_and_with_no_card_there_is_no_heading(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([['key' => 'guardianMissing', 'etag' => '"rf0473f9b9d1f10e01165013848525fc7"', 'count' => 0, 'oldestSince' => null, 'resolvable' => false, 'yours' => true]]));

        $response = $this->get('/admin')->assertOk();

        $response->assertDontSee('data-testid="needsAttention"', false)->assertDontSee('id="needsTitle"', false)->assertSee('Nothing needs attention.');
        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($response);
    }

    public function test_each_task_list_that_holds_something_is_a_card_with_its_count_title_and_when_its_oldest_began(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([
            ['key' => 'guardianMissing', 'etag' => '"rf0473f9b9d1f10e01165013848525fc7"', 'count' => 1, 'oldestSince' => self::at('-6 days'), 'resolvable' => false, 'yours' => true],
            ['key' => 'unreachable', 'etag' => '"r507de7d18db9cc0f9be3bf85084c5879"', 'count' => 0, 'oldestSince' => null, 'resolvable' => false, 'yours' => true],
            ['key' => 'paymentsToRecover', 'etag' => '"r95fe5c7e8f0120170e2d1f84a5b69ee0"', 'count' => 3, 'oldestSince' => self::at('-2 hours'), 'resolvable' => false, 'yours' => true],
            ['key' => 'accountingPostings', 'etag' => '"r00000000000000000000000000000000"', 'count' => 2, 'oldestSince' => self::at('-3 days'), 'resolvable' => false, 'yours' => true],
        ]));

        $response = $this->get('/admin')->assertOk();
        $html = (string) $response->getContent();

        $response->assertSee('3 things need attention.');
        $this->assertStringContainsString('<h2 class="h3 mb-3" id="needsTitle">Needs Attention <span class="badge bg-warning-lt ms-1" data-testid="needCount">3</span></h2>', $html);
        $response->assertSeeInOrder(['data-testid="need-guardianMissing"', 'href="http://localhost/admin/task-lists/guardianMissing"', 'Member under 18 has no guardian', '1', 'From 6 days ago',
            'data-testid="need-paymentsToRecover"', 'Payments failed', '3', 'The oldest is from 2 hours ago',
            'data-testid="need-accountingPostings"', 'href="http://localhost/admin/task-lists/accountingPostings"', 'Postings to mend', '2', 'The oldest is from 3 days ago'], false);
        $response->assertDontSee('data-testid="need-unreachable"', false);
        self::assertNothingInline($response);
    }

    public function test_a_task_list_given_for_its_settings_alone_draws_no_card_whatever_it_holds(): void
    {
        $this->holding(PermissionKey::SystemTaskListView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([
            ['key' => 'guardianMissing', 'etag' => '"rf0473f9b9d1f10e01165013848525fc7"', 'count' => 1, 'oldestSince' => self::at('-6 days'), 'resolvable' => false, 'yours' => true, 'roleIds' => [], 'posting' => ['mode' => 'none', 'destinations' => []]],
            ['key' => 'paymentsToRecover', 'etag' => '"r95fe5c7e8f0120170e2d1f84a5b69ee0"', 'count' => 3, 'oldestSince' => self::at('-2 hours'), 'resolvable' => false, 'yours' => false, 'roleIds' => [], 'posting' => ['mode' => 'none', 'destinations' => []]],
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="need-guardianMissing"', false)->assertDontSee('data-testid="need-paymentsToRecover"', false);
        $response->assertSee('1 thing needs attention.');
    }

    public function test_a_task_list_key_this_frontend_does_not_know_is_a_card_that_leads_nowhere(): void
    {
        $this->holding();
        $this->api->respondWithAValueAdded('GET', '/api/v1/taskLists', 200, self::page([
            ['key' => 'laterList', 'etag' => '"rdfa24b4ad9f398720381d9f22f522400"', 'count' => 4, 'oldestSince' => null, 'resolvable' => false, 'yours' => true],
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSee('data-testid="need-laterList"', false)->assertSee('Later list');
        $this->assertStringNotContainsString('<a', self::part((string) $response->getContent(), 'need-laterList'));
    }

    public function test_the_set_up_card_needs_the_permission_and_a_detail_not_set(): void
    {
        $this->holding(PermissionKey::SystemSettingView);
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"re465a3e359db4978c897a498a2e4ecc9"', 'name' => 'Organization name', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => ['name', 'currency'], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['Needs Attention', 'data-testid="need-setUp"', 'href="http://localhost/admin/settings/organizationName"', 'Organization details are not set', '2', 'Name, Currency'], false);
        $response->assertSee('1 thing needs attention.');
        $this->assertSame([], array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/settings')), 'No setting is read.');
    }

    public function test_without_the_permission_to_see_the_settings_there_is_no_set_up_card(): void
    {
        $this->holding();
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"re465a3e359db4978c897a498a2e4ecc9"', 'name' => 'Organization name', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => ['timeZone'], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertDontSee('data-testid="need-setUp"', false)->assertSee('Nothing needs attention.');
    }

    public function test_one_detail_not_set_is_named_in_the_singular(): void
    {
        $this->holding(PermissionKey::SystemSettingView);
        $this->api->always('GET', '/api/v1/organization', 200, ['etag' => '"re465a3e359db4978c897a498a2e4ecc9"', 'name' => 'Organization name', 'timeZone' => self::ZONE, 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'reasonsToJoin' => null, 'aboutTeaching' => null, 'aboutMembership' => null, 'postalAddress' => [], 'ageBands' => [0, 16, 18], 'notSet' => ['timeZone'], 'waitlistMode' => 'everyone', 'calendarFeedUrl' => 'https://server.example.org/api/v1/calendarFeed', 'readsAccessCards' => false, 'challengeRequired' => false, 'referralsOn' => false, 'doorUnlockMaxSeconds' => 28800, 'gravatarEnabled' => true, 'feedbackButton' => true, 'adminMessageSender' => 'The admins', 'sessionTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true], 'firstTermStartsWithinDays' => 60, 'adminMessageSentAs' => 'organization']);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertSeeInOrder(['href="http://localhost/admin/settings/organizationTimeZone"', 'Organization detail is not set', 'Time zone'], false);
    }

    public function test_a_refusal_of_the_task_lists_is_shown_in_its_band(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/taskLists', 429, self::refusal('overLimit', 'Too many calls just now. Wait a minute.'));

        $this->get('/admin')->assertStatus(429)->assertSee('Too many requests. Wait 60 seconds and reload.')->assertSee('Needs Attention')->assertDontSee('Too many calls just now. Wait a minute.')->assertDontSee('A developer message');
    }

    public function test_a_refusal_of_the_task_lists_for_want_of_a_permission_draws_no_band(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/taskLists', 403, self::refusal('permissionMissing', 'You may not do that.'));

        $this->get('/admin')->assertOk()->assertDontSee('data-testid="needsAttention"', false)->assertDontSee('You may not do that.')->assertSee('Nothing needs attention.');
    }

    public function test_each_number_given_is_a_tile_with_its_second_line_and_no_definitions_are_drawn(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([
            self::metric('membersInGoodStanding', 'Members in good standing', 'People whose standing is good now.', 1412),
            self::metric('membersInGrace', 'Members in their grace period', 'People in grace now.', 6),
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['Numbers to watch', 'data-testid="number-membersInGoodStanding"', 'href="http://localhost/admin/people?status=good"', 'Members in good standing', '1,412', '6 more are in their grace period'], false);
        $response->assertDontSee('data-testid="number-membersInGrace"', false);
        $response->assertDontSee('What these numbers mean')->assertDontSee('People whose standing is good now.');
        self::assertNothingInline($response);
    }

    public function test_a_number_that_stopped_at_its_ceiling_reads_more_than_and_a_tile_whose_metric_is_not_given_is_not_drawn(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([
            self::metric('membersInGoodStanding', 'Members in good standing', 'People whose standing is good now.', 10000, true),
        ]));
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([]));

        $this->get('/admin')->assertOk()->assertSee('More than 10,000')->assertDontSee('grace period');
        $this->get('/admin')->assertOk()->assertDontSee('data-testid="number-membersInGoodStanding"', false)->assertDontSee('Numbers to watch');
    }

    public function test_the_payments_collected_tile_shows_the_amount_and_this_month(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MoneyChargeView, PermissionKey::MoneyPaymentView, PermissionKey::MoneyRefundOrderView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([self::collected(1234567)]));

        $response = $this->get('/admin')->assertOk();

        $this->assertSame('paymentsCollected', $this->api->callsTo('GET', '/api/v1/metrics')[0]['query']['key'] ?? null);
        $tile = self::part((string) $response->getContent(), 'number-paymentsCollected');
        $this->assertMatchesRegularExpression('#<div class="mh-tile">\s*<span class="mh-tile__label">Payments collected</span>\s*<span class="mh-tile__figure" data-testid="count">\$12,345\.67</span>\s*<span class="small text-secondary" data-testid="note">This month</span>\s*</div>#', $tile);
    }

    public function test_without_the_permission_to_list_payments_the_payments_collected_tile_is_not_drawn_nor_its_key_asked(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([self::collected(500)]));

        $this->get('/admin')->assertOk()->assertDontSee('data-testid="number-paymentsCollected"', false);

        $this->assertSame('membersInGoodStanding,membersInGrace', $this->api->callsTo('GET', '/api/v1/metrics')[0]['query']['key'] ?? null);
    }

    public function test_the_seats_filled_tile_shows_its_percent_its_line_its_progress_and_leads_to_the_week_counted(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([self::seats(1230, 1500)]));

        $document = HTMLDocument::createFromString((string) $this->get('/admin')->assertOk()->getContent(), LIBXML_NOERROR);

        $link = $document->querySelector('[data-testid="number-seatsFilled"] a.mh-tile');
        $this->assertNotNull($link);
        $this->assertSame('http://localhost/admin/sessions?from='.self::week()[0].'&until='.self::week()[1], $link->getAttribute('href'));
        $this->assertSame('82%', $link->querySelector('[data-testid="count"]')?->textContent);
        $this->assertSame('1,230 of 1,500 seats this week', $link->querySelector('[data-testid="note"]')?->textContent);
        $progress = $link->querySelector('progress[data-testid="progress"]');
        $this->assertNotNull($progress);
        $this->assertSame(['1230', '1500', 'Seats filled'], [$progress->getAttribute('value'), $progress->getAttribute('max'), $progress->getAttribute('aria-label')]);
    }

    public function test_with_no_seats_offered_the_seats_filled_tile_says_so_and_draws_no_progress(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([self::seats(0, 0)]));

        $tile = self::part((string) $this->get('/admin')->assertOk()->getContent(), 'number-seatsFilled');

        $this->assertStringContainsString('<span class="mh-tile__figure" data-testid="count">0</span>', $tile);
        $this->assertStringContainsString('data-testid="note">No seats this week</span>', $tile);
        $this->assertStringNotContainsString('<progress', $tile);
    }

    public function test_the_tiles_stand_in_the_order_of_their_positions(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView, PermissionKey::MoneyChargeView, PermissionKey::MoneyPaymentView, PermissionKey::MoneyRefundOrderView, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([
            self::seats(3, 4),
            self::collected(900),
            self::metric('membersInGoodStanding', 'Members in good standing', 'People whose standing is good now.', 12),
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['data-testid="number-membersInGoodStanding"', 'data-testid="number-paymentsCollected"', 'data-testid="number-seatsFilled"'], false);
    }

    public function test_a_refusal_of_the_metrics_is_shown_in_its_band(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/metrics', 503, self::refusal('unavailable', 'The member system is busy. Try again soon.'));

        $this->get('/admin')->assertOk()->assertSeeInOrder(['Numbers to watch', 'The member system is busy. Try again soon.']);
    }

    public function test_the_bands_stand_in_their_order(): void
    {
        $this->holding(PermissionKey::ReportsMetricView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([['key' => 'systemFaults', 'etag' => '"r5b60f1ab8abe354ddeb61a6c3825049f"', 'count' => 2, 'oldestSince' => self::at('-1 day'), 'resolvable' => true, 'yours' => true]]));
        $this->api->respond('GET', '/api/v1/metrics', 200, self::page([self::metric('membersInGoodStanding', 'Members in good standing', 'People whose standing is good now.', 3)]));

        $this->changelog(['writtenAt' => CarbonImmutable::now('UTC')->toAtomString(), 'days' => 30, 'entries' => [['commit' => 'a1a1a1a1a', 'committedOn' => CarbonImmutable::now('UTC')->format('Y-m-d'), 'type' => 'New', 'subject' => 'the band', 'text' => 'The home shows what is new.']]]);

        $this->get('/admin')->assertOk()->assertSeeInOrder(['data-testid="shortcuts"', 'data-testid="needsAttention"', 'System faults', 'data-testid="numbers"', 'data-testid="whatsNew"'], false);
    }

    public function test_what_s_new_draws_each_day_newest_first_with_new_before_fixed_and_each_prefix_as_a_badge(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $today = CarbonImmutable::now('UTC');
        $this->changelog(['writtenAt' => $today->toAtomString(), 'days' => 30, 'entries' => [
            ['commit' => 'c3c3c3c3c', 'committedOn' => $today->format('Y-m-d'), 'type' => 'Update', 'subject' => 'the list bar', 'text' => 'The list bar keeps its filters.'],
            ['commit' => 'b2b2b2b2b', 'committedOn' => $today->format('Y-m-d'), 'type' => 'Fixed', 'subject' => 'a refund', 'text' => 'A refund of a split payment goes through.'],
            ['commit' => 'a1a1a1a1a', 'committedOn' => $today->format('Y-m-d'), 'type' => 'New', 'subject' => 'the band', 'text' => 'The home shows what is new.'],
            ['commit' => 'd4d4d4d4d', 'committedOn' => $today->subDays(3)->format('Y-m-d'), 'type' => 'New', 'subject' => 'an older one', 'text' => 'Sessions can repeat.'],
            ['commit' => 'e5e5e5e5e', 'committedOn' => $today->subDays(40)->format('Y-m-d'), 'type' => 'New', 'subject' => 'too old', 'text' => 'Something from long ago.'],
        ]]);

        $response = $this->get('/admin')->assertOk();

        $band = self::part((string) $response->getContent(), 'whatsNew');
        $organization = $this->app->make(OrganizationTime::class);
        $this->assertSame(1, preg_match_all('#<h3[^>]*>'.preg_quote($organization->showDay(new \DateTimeImmutable($today->format('Y-m-d'), $organization->zone())), '#').'</h3>#', $band));
        $this->assertSame(2, substr_count($band, '<h3'));
        $this->assertMatchesRegularExpression('#<span class="badge bg-success-lt[^"]*">New</span><span>The home shows what is new\.</span>#', $band);
        $response->assertSeeInOrder(["What's new", 'The home shows what is new.', 'A refund of a split payment goes through.', 'The list bar keeps its filters.', 'Sessions can repeat.']);
        $this->assertStringNotContainsString('Something from long ago.', $band);
        $this->assertStringNotContainsString('a1a1a1a1a', $band, 'No commit is named on the page.');
    }

    public function test_what_s_new_is_not_drawn_where_its_file_is_missing(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        $this->changelog(null);

        $this->get('/admin')->assertOk()->assertDontSee('data-testid="whatsNew"', false)->assertDontSee("What's new");
    }

    public function test_the_menu_offers_each_section_to_a_person_the_api_says_may_use_it_and_draws_the_rest_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPlanView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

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
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertMatchesRegularExpression('#<a class="nav-link" href="http://localhost/admin"\s+aria-current="page"\s*><span class="nav-link-title">Home</span></a>#', $html);
        $this->assertMatchesRegularExpression('#<a class="nav-link" href="[^"]+"\s*><span class="nav-link-title">API documentation</span></a>#', $html, 'The API documentation is open to everyone signed in.');
        foreach (['People', 'Demand', 'Settings'] as $label) {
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
        $this->holding(PermissionKey::MembersReferralCodeMineEdit);
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertStringNotContainsString('data-testid="areaSwitch', $html, 'Searching the website directory is held by standing, not given by a role.');
    }

    public function test_the_menu_of_a_person_offered_many_screens_is_in_groups_with_the_homes_group_open(): void
    {
        $this->holding(
            PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersMembershipView, PermissionKey::MembersReferralView, PermissionKey::MembersPlanView,
            PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView, PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView, PermissionKey::SystemClientView, PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView,
            PermissionKey::SystemLogEntryView, PermissionKey::SystemAuditEntryView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView,
        );
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));
        // The home's cards for the plugins and the failed jobs, which two of these permissions draw.
        $this->api->respond('GET', '/api/v1/plugins', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/jobQueueItems', 200, self::page([]));

        $response = $this->get('/admin')->assertOk();

        AdminScreenTestCase::assertMenuGroup($response, 'People', null);
        AdminScreenTestCase::assertMenuGroup($response, 'Ops Settings', false);
        AdminScreenTestCase::assertMenuGroup($response, 'Sys Settings', false);
        AdminScreenTestCase::assertMenuGroup($response, 'Reports', false);
        AdminScreenTestCase::assertMenuEntryIn($response, 'Home', null);
        AdminScreenTestCase::assertMenuEntryIn($response, 'People', null);
        AdminScreenTestCase::assertMenuEntryIn($response, 'Plans', 'Ops Settings');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Roles', 'Ops Settings');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Task lists', 'Ops Settings');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Audit trail', 'Reports');
        AdminScreenTestCase::assertMenuEntryIn($response, 'Plugins', 'Sys Settings');
        $response->assertSee('data-testid="areaSwitch"', false);
    }

    public function test_when_the_api_will_not_say_who_the_person_is_every_entry_that_asks_a_permission_is_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->always('GET', '/api/v1/tokens/current', 403, self::refusal('permissionMissing', 'You may not do that.'));
        $this->api->respond('GET', '/api/v1/taskLists', 200, self::page([]));

        $html = (string) $this->get('/admin')->assertOk()->getContent();

        $this->assertStringContainsString('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">People</span>', $html);
        $this->assertStringNotContainsString('href="http://localhost/admin/people"', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/permissions'));
    }

    /**
     * Point the home's What's new at a file of the test's own, holding what is given, or at none.
     *
     * @param  ?array<string, mixed>  $file  What the file holds; null for no file.
     */
    private function changelog(?array $file): void
    {
        $path = sys_get_temp_dir().'/changelog'.bin2hex(random_bytes(4)).'.json';
        if ($file !== null) {
            file_put_contents($path, json_encode($file, JSON_THROW_ON_ERROR));
            $this->beforeApplicationDestroyed(static function () use ($path): void {
                @unlink($path);
            });
        }
        $this->app->bind(Changelog::class, fn (): Changelog => new Changelog($path, $this->app->make(ClockInterface::class), $this->app->make(LoggerInterface::class)));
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
        return ['key' => $key, 'etag' => '"r2b48d4b06893ef1888dfe02e715b2034"', 'name' => $name, 'definition' => $definition, 'unit' => 'count', 'value' => $value, 'currency' => null, 'total' => null, 'previousValue' => null, 'from' => null, 'until' => null, 'valueIsMore' => $valueIsMore];
    }

    /**
     * The payments collected as listMetrics answers it: money of this month, with last month beside it.
     *
     * @param  int  $value  The amount, in minor units.
     * @return array<string, mixed>
     */
    private static function collected(int $value): array
    {
        return ['key' => 'paymentsCollected', 'etag' => '"r268491257d8e25262220c89d7d2d23a0"', 'name' => 'Payments collected', 'definition' => 'Money received this month, less refunds and credit paid out.', 'unit' => 'money', 'value' => $value, 'currency' => 'USD', 'total' => null, 'previousValue' => 100, 'from' => CarbonImmutable::now(self::ZONE)->startOfMonth()->format('Y-m-d'), 'until' => CarbonImmutable::now(self::ZONE)->endOfMonth()->format('Y-m-d'), 'valueIsMore' => false];
    }

    /**
     * The seats filled as listMetrics answers it: a part of the seats offered this week.
     *
     * @param  int  $value  The seats taken.
     * @param  int  $total  The seats offered.
     * @return array<string, mixed>
     */
    private static function seats(int $value, int $total): array
    {
        return ['key' => 'seatsFilled', 'etag' => '"r6b9e242a80030177f4c33d09dac9c09c"', 'name' => 'Seats filled', 'definition' => 'Seats taken of the seats offered by this week\'s published sessions.', 'unit' => 'count', 'value' => $value, 'currency' => null, 'total' => $total, 'previousValue' => null, 'from' => self::week()[0], 'until' => self::week()[1], 'valueIsMore' => false];
    }

    /**
     * This week, Monday to Sunday, in the organization's time zone, as the API writes its days.
     *
     * @return array{0: string, 1: string}
     */
    private static function week(): array
    {
        $now = CarbonImmutable::now(self::ZONE);

        return [$now->startOfWeek(CarbonImmutable::MONDAY)->format('Y-m-d'), $now->endOfWeek(CarbonImmutable::SUNDAY)->format('Y-m-d')];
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
