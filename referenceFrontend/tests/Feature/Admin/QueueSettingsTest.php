<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\ApiClient\QueueKey;
use App\Http\Controllers\Admin\Queues\ListQueueSettings;
use App\Http\Controllers\Admin\Queues\ShowQueue;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * A queue's settings (docs/design.md QUE-3, QUE-4, D155): the roles that work it and where it posts,
 * read with readQueue and listRoles and changed with changeQueue, offered to a person the API says may
 * manage queues, from a list of every queue and from the queue's own page. Saved in the modal, the
 * settings go back to the page under it, whose parts are redrawn in place.
 */
final class QueueSettingsTest extends AdminTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string QUEUE = '/api/v1/queues/securityEvents';

    /** A queue of the catalogue that the scripted server declares no part for, so it answers not found. */
    private const string UNDECLARED = 'classDemand';

    private const string HELPERS = 'RoleHelpersHelpers0001';

    private const string BOARD = 'RoleBoardBoardBoard001';

    private const string PLUGIN = 'PluginChatChatChat0001';

    public function test_a_manager_is_offered_every_queues_settings_from_the_menu_and_no_queue_the_server_does_not_declare(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        foreach (self::queueKeys() as $key) {
            if ($key === self::UNDECLARED) {
                $this->api->answer('GET', '/api/v1/queues/'.$key, 404, self::refusal('notFound', 'There is no such queue.'));
            } else {
                $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue([], 'none', [], $key));
            }
        }

        $page = $this->get('/admin/queues')->assertOk();

        $page->assertSee('<span class="nav-link-title">Needs Attention lists</span>', false)->assertSee('<title>Needs Attention', false);
        $page->assertSee('Who sees each list, and what it sends to chat')->assertDontSee('Queue settings')->assertDontSee('Who handles each queue');
        foreach (self::queueKeys() as $key) {
            if ($key !== self::UNDECLARED) {
                $page->assertSee('href="http://localhost/admin/queues/'.$key.'/settings"', false);
            }
        }
        $page->assertDontSee('/admin/queues/'.self::UNDECLARED.'/settings', false)->assertDontSee('There is no such queue.');
        self::assertNothingInline($page);
    }

    public function test_a_queue_the_server_refuses_at_the_records_is_not_listed(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        foreach (self::queueKeys() as $key) {
            if ('/api/v1/queues/'.$key === self::QUEUE) {
                $this->api->answer('GET', self::QUEUE, 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));
            } else {
                $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue([], 'none', [], $key));
            }
        }

        $page = $this->get('/admin/queues')->assertOk();

        $page->assertDontSee('/admin/queues/securityEvents/settings', false)->assertDontSee('You can&#039;t do that, or it doesn&#039;t exist.', false);
    }

    public function test_a_person_who_reaches_no_queue_is_answered_the_refused_page_naming_the_permission(): void
    {
        $this->holding();
        foreach (self::queueKeys() as $key) {
            $this->api->answer('GET', '/api/v1/queues/'.$key, 403, A::refusal('permissionMissing', 'You may not see the lists.', permission: 'system.queue.view'));
        }

        $page = $this->get('/admin/queues')->assertForbidden();

        $page->assertSeeText(ListQueueSettings::TITLE)->assertSeeInOrder(['You may not see the lists.', 'The permission missing is <code>system.queue.view</code>.'], false);
        $page->assertDontSee('data-testid="queueSettingsList"', false);
    }

    public function test_a_posting_the_frontend_does_not_know_is_listed_as_its_text(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        foreach (self::queueKeys() as $key) {
            if ('/api/v1/queues/'.$key !== self::QUEUE) {
                $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue([], 'none', [], $key));
            }
        }
        $this->api->answerWithAValueAdded('GET', self::QUEUE, 200, self::queue([self::BOARD], 'weeklyDigest', []));

        $page = $this->get('/admin/queues')->assertOk();

        $page->assertSee('Sends to chat in a way this page does not know')->assertDontSee('weeklyDigest');
    }

    public function test_a_queues_settings_with_a_posting_the_frontend_does_not_know_show_it_and_carry_it_as_drawn(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView);
        $this->api->answerWithAValueAdded('GET', self::QUEUE, 200, self::queue([self::BOARD], 'weeklyDigest', []));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([self::role(self::BOARD, 'Board')]));

        $page = $this->get('/admin/queues/securityEvents/settings')->assertOk();

        $page->assertSee('This list sends to chat in a way this page does not know.')->assertDontSee('<code>weeklyDigest</code>', false);
        $content = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#name="drawn\[mode\]" value="weeklyDigest"#', $content);
        $this->assertDoesNotMatchRegularExpression('#name="mode" value="\w+"\s+required\s+checked#', $content);
        self::assertNothingInline($page);
    }

    public function test_a_person_who_may_not_manage_queues_is_not_offered_them(): void
    {
        $this->holding(PermissionKey::SystemQueueItemMineEdit, PermissionKey::SystemQueueItemMineRelease, PermissionKey::SystemQueueItemMineTake, PermissionKey::SystemQueueItemMineView);
        $this->api->answer('GET', '/api/v1/queues/securityEvents/items', 200, self::page([]));

        $this->get('/admin/queues/securityEvents')->assertOk()->assertDontSee('href="http://localhost/admin/queues/securityEvents/settings"', false)
            ->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Needs Attention lists</span>', false);
    }

    public function test_a_queues_settings_show_its_roles_ticked_and_where_it_posts_and_are_linked_from_the_queue(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView, PermissionKey::SystemQueueItemMineEdit, PermissionKey::SystemQueueItemMineRelease, PermissionKey::SystemQueueItemMineTake, PermissionKey::SystemQueueItemMineView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView);
        $this->api->answer('GET', '/api/v1/queues/securityEvents/items', 200, self::page([]));
        $this->api->answer('GET', self::QUEUE, 200, self::queue([self::BOARD], 'dailySummary', [['pluginId' => self::PLUGIN, 'place' => 'adminAlerts']]));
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
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        $this->api->answer('PATCH', self::QUEUE, 200, self::queue([self::HELPERS, self::BOARD], 'eachItem', []));

        $this->post('/admin/queues/securityEvents/settings', ['etag' => self::TAG,
            'roleIds' => [self::HELPERS, self::BOARD],
            'mode' => 'eachItem',
            'places' => [
                ['pluginId' => self::PLUGIN, 'place' => 'adminAlerts'],
                ['pluginId' => '', 'place' => ''],
                ['pluginId' => self::PLUGIN, 'place' => 'second place'],
            ],
        ])->assertRedirect('http://localhost/admin/queues/securityEvents/settings')->assertSessionHas('admin.done', 'The list\'s settings were saved.');

        $this->assertSame([
            'roleIds' => [self::BOARD, self::HELPERS],
            'posting' => ['mode' => 'eachItem', 'sharedPlaces' => [
                ['pluginId' => self::PLUGIN, 'place' => 'adminAlerts'],
                ['pluginId' => self::PLUGIN, 'place' => 'second place'],
            ]],
        ], $this->api->callsTo('PATCH', self::QUEUE)[0]['body']);
    }

    public function test_with_script_off_remove_saves_nothing_and_draws_the_channels_left_with_add_under_them(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        $this->api->always('GET', self::QUEUE, 200, self::queue([self::BOARD], 'eachItem', [['pluginId' => self::PLUGIN, 'place' => 'adminAlerts'], ['pluginId' => self::PLUGIN, 'place' => 'second place']]));

        $this->post('/admin/queues/securityEvents/settings', ['etag' => self::TAG, 'roleIds' => [self::BOARD], 'mode' => 'eachItem',
            'places' => [['pluginId' => self::PLUGIN, 'place' => 'adminAlerts'], ['pluginId' => self::PLUGIN, 'place' => 'second place']], 'mhRepeater' => 'remove places 0'])
            ->assertRedirect('http://localhost/admin/queues/securityEvents/settings');

        $this->assertSame([], $this->api->callsTo('PATCH', self::QUEUE), 'Remove saves nothing.');
        $form = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/admin/queues/securityEvents/settings')->assertOk()->getContent());
        $this->assertSame(1, substr_count($form, 'data-testid="sharedPlace"'), 'The channel left.');
        $this->assertStringContainsString('name="places[1][place]" value="second place"', $form);
        $this->assertStringContainsString('>+ Add channel</button>', $form);
        $this->assertStringNotContainsString('Leave a row empty', $form);
    }

    public function test_no_role_ticked_is_first_confirmed_naming_the_queue_and_then_takes_it_from_every_role(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        $this->api->answer('PATCH', self::QUEUE, 200, self::queue([], 'none', []));
        $drawn = ['roleIds' => [self::BOARD], 'mode' => 'none'];

        $confirm = $this->post('/admin/queues/securityEvents/settings', ['etag' => self::TAG, 'mode' => 'none', 'places' => [['pluginId' => '', 'place' => '']], 'drawn' => $drawn])->assertOk();

        $this->assertCount(0, $this->api->callsTo('PATCH', self::QUEUE), 'Nothing is sent before the confirm.');
        $confirm->assertSee('data-testid="confirmNoRole"', false)->assertSee('Leave Security events with no role?')->assertSee('nobody will see the items in Security events');
        $confirm->assertSee('data-mh-modal-body', false)->assertSee('>Save</button>', false);
        $content = (string) $confirm->getContent();
        $this->assertStringContainsString('<input type="hidden" name="drawn[roleIds][0]" value="'.self::BOARD.'">', $content);
        $this->assertStringContainsString('<input type="hidden" name="noRoleConfirmed" value="1">', $content);
        $this->assertSame(1, substr_count($content, 'name="etag"'), 'The confirm carries the tag the settings were sent with, once.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $content);
        self::assertEveryFormCarriesTheToken($confirm);
        self::assertNothingInline($confirm);

        $this->post('/admin/queues/securityEvents/settings', ['etag' => self::TAG, 'mode' => 'none', 'places' => [['pluginId' => '', 'place' => '']], 'drawn' => $drawn, 'noRoleConfirmed' => '1'])
            ->assertRedirect('http://localhost/admin/queues/securityEvents/settings')->assertSessionHas('admin.done', 'The list\'s settings were saved.');

        $this->assertSame(['roleIds' => []], $this->api->callsTo('PATCH', self::QUEUE)[0]['body']);
        $this->assertSame(self::TAG, $this->api->callsTo('PATCH', self::QUEUE)[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_queues_settings_open_in_the_modal_and_giving_it_to_no_role_is_asked_in_the_same_modal(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        $this->api->always('GET', self::QUEUE, 200, self::queue([self::BOARD], 'none', []));
        $this->api->answer('PATCH', self::QUEUE, 200, self::queue([], 'none', []));
        $fromModal = [AnswerModal::HEADER => '1'];
        $drawn = ['roleIds' => [self::BOARD], 'mode' => 'none'];

        $form = (string) $this->get('/admin/queues/securityEvents/settings', $fromModal)->assertOk()->getContent();
        $confirm = $this->from('http://localhost/admin/queues')->post('/admin/queues/securityEvents/settings', ['etag' => self::TAG, 'mode' => 'none', 'drawn' => $drawn], $fromModal);
        $saved = $this->from('http://localhost/admin/queues')->post('/admin/queues/securityEvents/settings', ['etag' => self::TAG, 'mode' => 'none', 'drawn' => $drawn, 'noRoleConfirmed' => '1'], $fromModal);

        $this->assertSame(1, substr_count($form, 'data-mh-modal-body'));
        $this->assertStringContainsString('data-mh-modal-title="Security events: settings"', $form);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/queues" data-mh-modal-close>Cancel</a>', $form);
        $confirm->assertOk()->assertSee('data-mh-modal-title="Leave Security events with no role?"', false);
        $this->assertSame(1, substr_count((string) $confirm->getContent(), 'data-mh-modal-body'), 'The question is drawn in the modal that asked it.');
        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/queues');
        $this->assertCount(1, $this->api->callsTo('PATCH', self::QUEUE), 'Only the confirmed form is sent.');
    }

    public function test_a_save_in_the_modal_closes_into_the_page_it_was_opened_from_redrawn(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView, PermissionKey::SystemQueueItemMineEdit, PermissionKey::SystemQueueItemMineRelease, PermissionKey::SystemQueueItemMineTake, PermissionKey::SystemQueueItemMineView);
        foreach (self::queueKeys() as $key) {
            $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue([self::BOARD], 'none', [], $key));
        }
        $this->api->always('PATCH', self::QUEUE, 200, self::queue([self::BOARD], 'eachItem', []));
        $this->api->answer('GET', '/api/v1/queues/securityEvents/items', 200, self::page([]));
        $drawn = ['roleIds' => [self::BOARD], 'mode' => 'none'];
        $sent = ['etag' => self::TAG, 'roleIds' => [self::BOARD], 'mode' => 'eachItem', 'drawn' => $drawn];

        $this->call('POST', '/admin/queues/securityEvents/settings', $sent, [], [], InPlace::fromModal('http://localhost/admin/queues'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/queues');
        $list = (string) $this->get('/admin/queues', InPlace::read(ListQueueSettings::LIST))->assertOk()->getContent();
        $this->call('POST', '/admin/queues/securityEvents/settings', $sent, [], [], InPlace::fromModal('http://localhost/admin/queues/securityEvents?taken=no'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/queues/securityEvents?taken=no');
        $this->call('POST', '/admin/queues/securityEvents/settings', $sent, [], [], InPlace::fromModal('http://elsewhere.example/admin/queues'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/queues/securityEvents/settings');

        $this->assertStringContainsString('data-testid="queueSettings-securityEvents"', InPlace::part($list, ListQueueSettings::LIST));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The list&#039;s settings were saved.</div>', $list);
        $this->assertStringContainsString('data-mh-target="'.ShowQueue::ITEMS.'"', (string) $this->get('/admin/queues/securityEvents')->getContent(), 'The queue\'s own page names its items for the modal.');
    }

    public function test_a_queue_given_to_no_role_says_nobody_sees_its_items_on_its_settings_and_in_the_list(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        foreach (self::queueKeys() as $key) {
            $this->api->answer('GET', '/api/v1/queues/'.$key, 200, self::queue('/api/v1/queues/'.$key === self::QUEUE ? [] : [self::BOARD], 'none', [], $key));
        }
        $this->api->answer('GET', self::QUEUE, 200, self::queue([], 'none', []));

        $list = $this->get('/admin/queues')->assertOk();
        $settings = $this->get('/admin/queues/securityEvents/settings')->assertOk();

        $this->assertSame(1, substr_count((string) $list->getContent(), 'data-testid="givenToNoRole"'));
        $list->assertSee('No role handles it, so nobody sees its items');
        $settings->assertSee('data-testid="givenToNoRole"', false)->assertSee('No role handles Security events, so nobody sees its items.');
    }

    public function test_only_a_transport_that_carries_chat_to_a_shared_place_is_offered(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->answer('GET', self::QUEUE, 200, self::queue([self::BOARD], 'none', []));
        $this->api->answer('GET', '/api/v1/plugins', 200, self::page([
            self::transport(self::PLUGIN, 'Sample chat', ['carriesChat', 'toSharedPlace']),
            self::transport('PluginMailMailMail0001', 'Sample email', []),
            self::transport('PluginDirectDirect0001', 'Sample direct chat', ['carriesChat']),
        ]));

        $page = $this->get('/admin/queues/securityEvents/settings')->assertOk();

        $page->assertSee('<option value="'.self::PLUGIN.'"', false)->assertSee('Sample chat');
        $page->assertDontSee('PluginMailMailMail0001')->assertDontSee('PluginDirectDirect0001');
    }

    public function test_a_refused_change_comes_back_beside_the_form_in_the_apis_words_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView);
        $this->api->answer('PATCH', self::QUEUE, 422, self::refusal('unknownReference', 'A shared place must be at a transport that posts to one.', ['posting.sharedPlaces.0.pluginId' => 'This transport does not post to a shared place.']));
        $this->api->answer('GET', self::QUEUE, 200, self::queue([], 'none', []));
        $this->api->answer('GET', '/api/v1/roles', 200, self::page([self::role(self::HELPERS, 'Helpers')]));

        $this->post('/admin/queues/securityEvents/settings', ['etag' => self::TAG, 'roleIds' => [self::HELPERS], 'mode' => 'eachItem', 'places' => [['pluginId' => self::PLUGIN, 'place' => 'general']]])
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
        $this->holding(PermissionKey::SystemQueueEdit, PermissionKey::SystemQueueView);
        $this->api->answer('PATCH', self::QUEUE, 422, self::refusal('unknownReference', 'A shared place must be at a transport that posts to one.', ['posting.sharedPlaces.0.pluginId' => 'This transport does not post to a shared place.']));
        $this->api->answer('GET', self::QUEUE, 200, self::queue([self::BOARD], 'eachItem', [['pluginId' => self::PLUGIN, 'place' => 'adminAlerts']]));

        $this->post('/admin/queues/securityEvents/settings', ['etag' => self::TAG, 'roleIds' => [self::BOARD], 'mode' => 'eachItem', 'places' => [
            ['pluginId' => '', 'place' => ''],
            ['pluginId' => 'PluginMailMailMail0001', 'place' => 'refusedPlace'],
        ]])->assertRedirect('http://localhost/admin/queues/securityEvents/settings');
        $page = $this->get('/admin/queues/securityEvents/settings');

        $body = $this->api->callsTo('PATCH', self::QUEUE)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(['mode' => 'eachItem', 'sharedPlaces' => [['pluginId' => 'PluginMailMailMail0001', 'place' => 'refusedPlace']]], $body['posting'] ?? null);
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
        $this->post('/admin/queues/noSuchQueue/settings', ['etag' => self::TAG, 'mode' => 'none'])->assertNotFound();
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
     * @param  list<array{pluginId: string, place: string}>  $places  Where.
     * @param  string  $key  Its key.
     * @return array<string, mixed>
     */
    private static function queue(array $roleIds, string $mode, array $places, string $key = 'securityEvents'): array
    {
        return ['key' => $key, 'etag' => '"r786e5442713de84194eb5106e2c2ca3e"', 'count' => 0, 'oldestSince' => null, 'roleIds' => $roleIds, 'posting' => ['mode' => $mode, 'sharedPlaces' => $places]];
    }

    /**
     * A message transport as listPlugins answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  list<string>  $abilities  The abilities it declares.
     * @return array<string, mixed>
     */
    private static function transport(string $id, string $name, array $abilities): array
    {
        return PluginAnswers::withSettings([
            'id' => $id,
            'etag' => '"rda1baf52d936d2cac1c87fb912d61cdc"', 'name' => $name, 'capability' => 'messageTransportInterface', 'interfaceVersion' => '1', 'accessRuleVersion' => null, 'state' => 'inUse', 'fits' => true, 'unfitReason' => null, 'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => $abilities, 'settings' => [], 'leastAuthority' => null, 'incomingWebhookAddress' => null, 'listensTo' => [], 'recentFaultCount' => 0,
        ]);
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
        return ['id' => $id, 'etag' => '"rda1baf52d936d2cac1c87fb912d61cdc"', 'name' => $name, 'permissions' => [], 'needsCertifications' => [], 'createdAt' => self::at('-10 days'), 'updatedAt' => self::at('-9 days')];
    }
}
