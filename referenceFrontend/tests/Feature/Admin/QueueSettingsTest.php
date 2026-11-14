<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\ApiClient\QueueKey;

/**
 * A queue's settings (docs/design.md QUE-3, QUE-4, D155): the roles that work it and where it posts,
 * read with readQueue and listRoles and changed with changeQueue, offered to a person the API says may
 * manage queues, from a list of every queue and from the queue's own page.
 */
final class QueueSettingsTest extends AdminTestCase
{
    private const string QUEUE = '/api/v1/queues/securityEvents';

    /** A queue of the catalogue that the scripted server declares no part for, so it answers not found. */
    private const string UNDECLARED = 'leaving';

    private const string HELPERS = 'RoleHelpersHelpers0001';

    private const string BOARD = 'RoleBoardBoardBoard001';

    private const string PROVIDER = 'ProviderChatChatChat01';

    public function test_a_manager_is_offered_every_queues_settings_from_the_menu_and_no_queue_the_server_does_not_declare(): void
    {
        $this->holding(PermissionKey::SystemQueueManage);
        foreach (self::queueKeys() as $key) {
            if ($key === self::UNDECLARED) {
                $this->api->answer('GET', '/api/v1/queues/'.$key, 404, self::refusal('notFound', 'There is no such queue.'));
            } else {
                $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue([], 'none', [], $key));
            }
        }

        $page = $this->get('/admin/queues')->assertOk();

        $page->assertSee('<span class="nav-link-title">Queues</span>', false);
        foreach (self::queueKeys() as $key) {
            if ($key !== self::UNDECLARED) {
                $page->assertSee('href="http://localhost/admin/queues/'.$key.'/settings"', false);
            }
        }
        $page->assertDontSee('/admin/queues/'.self::UNDECLARED.'/settings', false)->assertDontSee('There is no such queue.');
        self::assertNothingInline($page);
    }

    public function test_a_posting_the_frontend_does_not_know_is_listed_as_its_text(): void
    {
        $this->holding(PermissionKey::SystemQueueManage);
        foreach (self::queueKeys() as $key) {
            if ('/api/v1/queues/'.$key !== self::QUEUE) {
                $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue([], 'none', [], $key));
            }
        }
        $this->api->answerWithAValueAdded('GET', self::QUEUE, 200, self::queue([self::BOARD], 'weeklyDigest', []));

        $page = $this->get('/admin/queues')->assertOk();

        $page->assertSee('Posts as weeklyDigest');
    }

    public function test_a_queues_settings_with_a_posting_the_frontend_does_not_know_show_it_and_carry_it_as_drawn(): void
    {
        $this->holding(PermissionKey::SystemQueueManage, PermissionKey::SystemRoleView);
        $this->api->answerWithAValueAdded('GET', self::QUEUE, 200, self::queue([self::BOARD], 'weeklyDigest', []));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([self::role(self::BOARD, 'Board')]));

        $page = $this->get('/admin/queues/securityEvents/settings')->assertOk();

        $page->assertSee('It posts as <code>weeklyDigest</code>, which this screen does not know.', false);
        $content = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#name="drawn\[mode\]" value="weeklyDigest"#', $content);
        $this->assertDoesNotMatchRegularExpression('#name="mode" value="\w+"\s+required\s+checked#', $content);
        self::assertNothingInline($page);
    }

    public function test_a_person_who_may_not_manage_queues_is_not_offered_them(): void
    {
        $this->holding(PermissionKey::SystemQueueWork);
        $this->api->answer('GET', '/api/v1/queues/securityEvents/items', 200, self::page([]));

        $this->get('/admin/queues/securityEvents')->assertOk()->assertDontSee('href="http://localhost/admin/queues/securityEvents/settings"', false)
            ->assertDontSee('<span class="nav-link-title">Queues</span>', false);
    }

    public function test_a_queues_settings_show_its_roles_ticked_and_where_it_posts_and_are_linked_from_the_queue(): void
    {
        $this->holding(PermissionKey::SystemQueueManage, PermissionKey::SystemQueueWork, PermissionKey::SystemRoleView);
        $this->api->answer('GET', '/api/v1/queues/securityEvents/items', 200, self::page([]));
        $this->api->answer('GET', self::QUEUE, 200, self::queue([self::BOARD], 'dailySummary', [['providerId' => self::PROVIDER, 'place' => 'adminAlerts']]));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([self::role(self::HELPERS, 'Helpers'), self::role(self::BOARD, 'Board')]));

        $this->get('/admin/queues/securityEvents')->assertSee('href="http://localhost/admin/queues/securityEvents/settings"', false);
        $page = $this->get('/admin/queues/securityEvents/settings')->assertOk();

        $page->assertSee('Board')->assertSee('Helpers');
        $content = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#value="'.self::BOARD.'"\s+checked#', $content);
        $this->assertDoesNotMatchRegularExpression('#value="'.self::HELPERS.'"\s+checked#', $content);
        $this->assertMatchesRegularExpression('#value="dailySummary"\s+required\s+checked#', $content);
        $page->assertSee('value="adminAlerts"', false);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/roles')[0]['query']['limit']);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_saving_sends_the_roles_ticked_and_the_posting_whole_and_says_so(): void
    {
        $this->holding(PermissionKey::SystemQueueManage);
        $this->api->answer('PATCH', self::QUEUE, 200, self::queue([self::HELPERS, self::BOARD], 'eachItem', []));

        $this->post('/admin/queues/securityEvents/settings', [
            'roleIds' => [self::HELPERS, self::BOARD],
            'mode' => 'eachItem',
            'places' => [
                ['providerId' => self::PROVIDER, 'place' => 'adminAlerts'],
                ['providerId' => '', 'place' => ''],
                ['providerId' => self::PROVIDER, 'place' => 'second place'],
            ],
        ])->assertRedirect('http://localhost/admin/queues/securityEvents/settings')->assertSessionHas('admin.done', 'The queue\'s settings were saved.');

        $this->assertSame([
            'roleIds' => [self::BOARD, self::HELPERS],
            'posting' => ['mode' => 'eachItem', 'sharedPlaces' => [
                ['providerId' => self::PROVIDER, 'place' => 'adminAlerts'],
                ['providerId' => self::PROVIDER, 'place' => 'second place'],
            ]],
        ], $this->api->callsTo('PATCH', self::QUEUE)[0]['body']);
    }

    public function test_no_role_ticked_is_first_confirmed_naming_the_queue_and_then_takes_it_from_every_role(): void
    {
        $this->holding(PermissionKey::SystemQueueManage);
        $this->api->answer('PATCH', self::QUEUE, 200, self::queue([], 'none', []));
        $drawn = ['roleIds' => [self::BOARD], 'mode' => 'none'];

        $confirm = $this->post('/admin/queues/securityEvents/settings', ['mode' => 'none', 'places' => [['providerId' => '', 'place' => '']], 'drawn' => $drawn])->assertOk();

        $this->assertCount(0, $this->api->callsTo('PATCH', self::QUEUE), 'Nothing is sent before the confirm.');
        $confirm->assertSee('data-testid="confirmNoRole"', false)->assertSee('Give Security events to no role?')->assertSee('nobody is shown the items of Security events');
        $content = (string) $confirm->getContent();
        $this->assertStringContainsString('<input type="hidden" name="drawn[roleIds][0]" value="'.self::BOARD.'">', $content);
        $this->assertStringContainsString('<input type="hidden" name="noRoleConfirmed" value="1">', $content);
        self::assertEveryFormCarriesTheToken($confirm);
        self::assertNothingInline($confirm);

        $this->post('/admin/queues/securityEvents/settings', ['mode' => 'none', 'places' => [['providerId' => '', 'place' => '']], 'drawn' => $drawn, 'noRoleConfirmed' => '1'])
            ->assertRedirect('http://localhost/admin/queues/securityEvents/settings')->assertSessionHas('admin.done', 'The queue\'s settings were saved.');

        $this->assertSame(['roleIds' => []], $this->api->callsTo('PATCH', self::QUEUE)[0]['body']);
    }

    public function test_a_queue_given_to_no_role_says_nobody_sees_its_items_on_its_settings_and_in_the_list(): void
    {
        $this->holding(PermissionKey::SystemQueueManage);
        foreach (self::queueKeys() as $key) {
            $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue('/api/v1/queues/'.$key === self::QUEUE ? [] : [self::BOARD], 'none', [], $key));
        }
        $this->api->answer('GET', self::QUEUE, 200, self::queue([], 'none', []));

        $list = $this->get('/admin/queues')->assertOk();
        $settings = $this->get('/admin/queues/securityEvents/settings')->assertOk();

        $this->assertSame(1, substr_count((string) $list->getContent(), 'data-testid="givenToNoRole"'));
        $list->assertSee('Given to no role, so nobody sees its items');
        $settings->assertSee('data-testid="givenToNoRole"', false)->assertSee('Security events is given to no role, so nobody is shown its items.');
    }

    public function test_only_a_transport_that_carries_chat_to_a_shared_place_is_offered(): void
    {
        $this->holding(PermissionKey::SystemQueueManage, PermissionKey::SystemProviderView);
        $this->api->answer('GET', self::QUEUE, 200, self::queue([self::BOARD], 'none', []));
        $this->api->answer('GET', '/api/v1/providers', 200, self::page([
            self::transport(self::PROVIDER, 'Sample chat', ['carriesChat', 'toSharedPlace']),
            self::transport('ProviderMailMailMail01', 'Sample email', []),
            self::transport('ProviderDirectDirect01', 'Sample direct chat', ['carriesChat']),
        ]));

        $page = $this->get('/admin/queues/securityEvents/settings')->assertOk();

        $page->assertSee('<option value="'.self::PROVIDER.'"', false)->assertSee('Sample chat');
        $page->assertDontSee('ProviderMailMailMail01')->assertDontSee('ProviderDirectDirect01');
    }

    public function test_a_refused_change_comes_back_beside_the_form_in_the_apis_words_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::SystemQueueManage, PermissionKey::SystemRoleView);
        $this->api->answer('PATCH', self::QUEUE, 422, self::refusal('unknownReference', 'A shared place must be at a transport that posts to one.', ['posting.sharedPlaces.0.providerId' => 'This transport does not post to a shared place.']));
        $this->api->answer('GET', self::QUEUE, 200, self::queue([], 'none', []));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([self::role(self::HELPERS, 'Helpers')]));

        $this->post('/admin/queues/securityEvents/settings', ['roleIds' => [self::HELPERS], 'mode' => 'eachItem', 'places' => [['providerId' => self::PROVIDER, 'place' => 'general']]])
            ->assertRedirect('http://localhost/admin/queues/securityEvents/settings');
        $page = $this->get('/admin/queues/securityEvents/settings');

        $page->assertSee('A shared place must be at a transport that posts to one.')->assertSee('data-code="unknownReference"', false);
        $page->assertSee('This transport does not post to a shared place.')->assertSee('value="general"', false);
        $content = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#value="'.self::HELPERS.'"\s+checked#', $content);
        $this->assertMatchesRegularExpression('#value="eachItem"\s+required\s+checked#', $content);
    }

    public function test_a_refused_place_below_an_emptied_row_is_marked_on_the_row_it_was_typed_in(): void
    {
        $this->holding(PermissionKey::SystemQueueManage);
        $this->api->answer('PATCH', self::QUEUE, 422, self::refusal('unknownReference', 'A shared place must be at a transport that posts to one.', ['posting.sharedPlaces.0.providerId' => 'This transport does not post to a shared place.']));
        $this->api->answer('GET', self::QUEUE, 200, self::queue([self::BOARD], 'eachItem', [['providerId' => self::PROVIDER, 'place' => 'adminAlerts']]));

        $this->post('/admin/queues/securityEvents/settings', ['roleIds' => [self::BOARD], 'mode' => 'eachItem', 'places' => [
            ['providerId' => '', 'place' => ''],
            ['providerId' => 'ProviderMailMailMail01', 'place' => 'refusedPlace'],
        ]])->assertRedirect('http://localhost/admin/queues/securityEvents/settings');
        $page = $this->get('/admin/queues/securityEvents/settings');

        $body = $this->api->callsTo('PATCH', self::QUEUE)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(['mode' => 'eachItem', 'sharedPlaces' => [['providerId' => 'ProviderMailMailMail01', 'place' => 'refusedPlace']]], $body['posting'] ?? null);
        $content = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="place-1-place" name="places\[1\]\[place\]" value="refusedPlace"#', $content);
        $this->assertDoesNotMatchRegularExpression('#is-invalid" id="place-0-#', $content);
    }

    public function test_a_queue_the_api_will_not_show_is_its_refusal_and_an_unknown_key_is_not_found(): void
    {
        $this->holding();
        $this->api->answer('GET', self::QUEUE, 403, self::refusal('permissionMissing', 'You may not manage queues.'));

        $this->get('/admin/queues/securityEvents/settings')->assertForbidden()->assertSee('You may not manage queues.');
        $this->get('/admin/queues/noSuchQueue/settings')->assertNotFound();
        $this->post('/admin/queues/noSuchQueue/settings', ['mode' => 'none'])->assertNotFound();
    }

    /**
     * Every queue's key, from the client's catalogue, since the list page reads each one.
     *
     * @return list<string>
     */
    private static function queueKeys(): array
    {
        return array_map(static fn (QueueKey $key): string => $key->value, QueueKey::cases());
    }

    /**
     * A queue as readQueue answers it.
     *
     * @param  list<string>  $roleIds  The roles it is given to.
     * @param  string  $mode  How it posts.
     * @param  list<array{providerId: string, place: string}>  $places  Where.
     * @param  string  $key  Its key.
     * @return array<string, mixed>
     */
    private static function queue(array $roleIds, string $mode, array $places, string $key = 'securityEvents'): array
    {
        return ['key' => $key, 'count' => 0, 'roleIds' => $roleIds, 'posting' => ['mode' => $mode, 'sharedPlaces' => $places]];
    }

    /**
     * A message transport as listProviders answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  list<string>  $abilities  The abilities it declares.
     * @return array<string, mixed>
     */
    private static function transport(string $id, string $name, array $abilities): array
    {
        return [
            'id' => $id, 'name' => $name, 'capability' => 'messageTransport', 'interfaceVersion' => '1', 'state' => 'inUse', 'fits' => true, 'unfitReason' => null,
            'abilities' => $abilities, 'settings' => [], 'leastAuthority' => null, 'incomingWebhookAddress' => null, 'listensTo' => [], 'recentFaultCount' => 0,
        ];
    }

    /**
     * A role as listRoles answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function role(string $id, string $name): array
    {
        $levels = array_fill_keys(['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'], 'none');

        return ['id' => $id, 'name' => $name, 'levels' => $levels, 'permissionsApart' => [], 'createdAt' => self::at('-10 days'), 'updatedAt' => self::at('-9 days')];
    }
}
