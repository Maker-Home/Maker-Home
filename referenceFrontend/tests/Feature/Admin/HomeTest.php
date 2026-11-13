<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;

/**
 * The admin home (docs/design.md QUE-1): the person's queues with a count on each, and the menu, which
 * offers only what the API says the person may do.
 */
final class HomeTest extends AdminTestCase
{
    public function test_the_home_lists_the_persons_queues_with_a_count_on_each(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([
            ['key' => 'guardianMissing', 'count' => 3, 'roleIds' => ['RoleRoleRoleRoleRole01'], 'posting' => ['mode' => 'none', 'sharedPlaces' => []]],
            ['key' => 'systemFaults', 'count' => 0, 'roleIds' => ['RoleRoleRoleRoleRole01'], 'posting' => ['mode' => 'dailySummary', 'sharedPlaces' => []]],
        ]));

        $response = $this->get('/admin')->assertOk();

        $response->assertSeeInOrder(['Guardian missing', '3', 'System faults', '0']);
        $response->assertSee('href="http://localhost/admin/queues/guardianMissing"', false);
        $response->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($response);
    }

    public function test_the_next_page_of_queues_is_asked_with_the_apis_cursor(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([
            ['key' => 'unreachable', 'count' => 1, 'roleIds' => [], 'posting' => ['mode' => 'none', 'sharedPlaces' => []]],
        ], 'theNextCursor'));
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $this->get('/admin')->assertSee('href="http://localhost/admin?cursor=theNextCursor"', false);
        $this->get('/admin?cursor=theNextCursor')->assertOk()->assertSee('First page');

        $this->assertSame(['cursor' => 'theNextCursor'], $this->api->callsTo('GET', '/api/v1/queues')[1]['query']);
    }

    public function test_a_person_who_works_no_queue_is_told_so_whether_the_api_lists_none_or_refuses(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/queues', 403, self::refusal('permissionMissing', 'You may not do that.'));

        $this->get('/admin')->assertOk()->assertSee('data-testid="noQueues"', false);
        $this->get('/admin')->assertOk()->assertSee('data-testid="noQueues"', false)->assertDontSee('You may not do that.');
    }

    public function test_a_refusal_of_the_queues_is_shown_in_the_apis_words(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 429, self::refusal('overLimit', 'Too many calls just now. Wait a minute.'));

        $this->get('/admin')->assertOk()->assertSee('Too many calls just now. Wait a minute.')->assertDontSee('A developer message');
    }

    public function test_the_menu_offers_each_section_only_to_a_person_the_api_says_may_use_it(): void
    {
        $this->holding(PermissionKey::MembersPersonList, PermissionKey::MembersPlanView);
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertStringContainsString('<span class="nav-link-title">People</span>', $html);
        $this->assertStringContainsString('<span class="nav-link-title">Plans</span>', $html);
        $this->assertStringNotContainsString('<span class="nav-link-title">Memberships</span>', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/permissions'));
    }

    public function test_a_person_the_api_holds_nothing_for_is_offered_only_the_home(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->getContent();

        $this->assertSame(1, preg_match_all('/<span class="nav-link-title">/', $html));
        $this->assertStringContainsString('<span class="nav-link-title">Home</span>', $html);
    }

    public function test_when_the_api_will_not_say_who_the_person_is_nothing_is_offered(): void
    {
        $this->holding(PermissionKey::MembersPersonList);
        $this->api->always('GET', '/api/v1/tokens/current', 403, self::refusal('permissionMissing', 'You may not do that.'));
        $this->api->answer('GET', '/api/v1/queues', 200, self::page([]));

        $html = (string) $this->get('/admin')->assertOk()->getContent();

        $this->assertStringNotContainsString('<span class="nav-link-title">People</span>', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.self::ME.'/permissions'));
    }
}
