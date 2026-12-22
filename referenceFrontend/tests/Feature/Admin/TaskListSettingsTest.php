<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\ApiClient\TaskListKey;
use App\Http\Controllers\Admin\TaskLists\ListTaskListSettings;
use App\Http\Controllers\Admin\TaskLists\ShowTaskList;
use App\Http\Middleware\RespondToModal;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * A task list's settings (docs/design.md QUE-3, QUE-4, D155): the roles that work it and where it posts,
 * read with readTaskList and listRoles and changed with changeTaskList, offered to a person the API says may
 * manage task lists, from a list of every task list and from the task list's own page. Saved in the modal, the
 * settings go back to the page under it, whose parts are redrawn in place.
 */
final class TaskListSettingsTest extends AdminTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string TASK_LIST = '/api/v1/taskLists/securityEvents';

    /** A task list of the catalogue that the scripted server declares no part for, so it answers not found. */
    private const string UNDECLARED = 'demand';

    private const string HELPERS = 'RoleHelp';

    private const string BOARD = 'RoleBoar';

    private const string PLUGIN = 'PluginCh';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The list of task lists gives each one's settings where the person may read them; a test that scripts no
        // list has every task list read alone.
        $this->api->always('GET', '/api/v1/taskLists', 200, A::list([]));
    }

    public function test_a_manager_is_offered_every_task_lists_settings_from_the_menu_and_no_task_list_the_server_does_not_declare(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        foreach (self::taskListKeys() as $key) {
            if ($key === self::UNDECLARED) {
                $this->api->respond('GET', '/api/v1/taskLists/'.$key, 404, self::refusal('notFound', 'There is no such list.'));
            } else {
                $this->api->respond('GET', '/api/v1/taskLists/'.$key, 200, self::taskList([], 'none', [], $key));
            }
        }

        $page = $this->get('/admin/task-lists')->assertOk();

        $page->assertSee('<span class="nav-link-title">Task lists</span>', false)->assertSee('<title>Task lists', false);
        $page->assertSee('Who sees each list, and what it sends to chat')->assertDontSee('Needs Attention lists');
        foreach (self::taskListKeys() as $key) {
            if ($key !== self::UNDECLARED) {
                $page->assertSee('href="http://localhost/admin/task-lists/'.$key.'/settings"', false);
            }
        }
        $page->assertDontSee('/admin/task-lists/'.self::UNDECLARED.'/settings', false)->assertDontSee('There is no such list.');
        self::assertNothingInline($page);
    }

    public function test_the_page_reads_every_task_list_in_one_call_where_the_list_gives_each_ones_settings(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $this->api->respond('GET', '/api/v1/taskLists', 200, A::list(array_map(static fn (string $key): array => ['yours' => false, ...self::taskList([], 'none', [], $key)], self::taskListKeys())));

        $page = $this->get('/admin/task-lists')->assertOk();

        foreach (self::taskListKeys() as $key) {
            $page->assertSee('href="http://localhost/admin/task-lists/'.$key.'/settings"', false);
        }
        $reads = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->callsBesideTheOrganization());
        $this->assertSame(['GET /api/v1/tokens/current', 'GET /api/v1/taskLists'], $reads, 'Who is calling and the one list beside the organization: no task list is read alone.');
        $this->assertSame((string) count(TaskListKey::cases()), $this->api->callsTo('GET', '/api/v1/taskLists')[0]['query']['limit'] ?? null, 'One page holds the catalogue.');
    }

    public function test_a_task_list_the_server_refuses_at_the_records_is_not_listed(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        foreach (self::taskListKeys() as $key) {
            if ('/api/v1/taskLists/'.$key === self::TASK_LIST) {
                $this->api->respond('GET', self::TASK_LIST, 403, self::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.'));
            } else {
                $this->api->respond('GET', '/api/v1/taskLists/'.$key, 200, self::taskList([], 'none', [], $key));
            }
        }

        $page = $this->get('/admin/task-lists')->assertOk();

        $page->assertDontSee('/admin/task-lists/securityEvents/settings', false)->assertDontSee('You can&#039;t do that, or it doesn&#039;t exist.', false);
    }

    public function test_a_person_who_reaches_no_task_list_is_answered_the_refused_page_naming_the_permission(): void
    {
        // An admin by a role of their own, to whom a refusal names the permission missing.
        $this->holding(PermissionKey::MembersPersonView);
        foreach (self::taskListKeys() as $key) {
            $this->api->respond('GET', '/api/v1/taskLists/'.$key, 403, A::refusal('permissionMissing', 'You may not see the lists.', permission: 'system.taskList.view'));
        }

        $page = $this->get('/admin/task-lists')->assertForbidden();

        $page->assertSeeText(ListTaskListSettings::TITLE)->assertSeeInOrder(['You may not see the lists.', 'The permission missing is <code>system.taskList.view</code>.'], false);
        $page->assertDontSee('data-testid="taskListSettingsList"', false);
    }

    public function test_a_posting_the_frontend_does_not_know_is_listed_as_its_text(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        foreach (self::taskListKeys() as $key) {
            if ('/api/v1/taskLists/'.$key !== self::TASK_LIST) {
                $this->api->respond('GET', '/api/v1/taskLists/'.$key, 200, self::taskList([], 'none', [], $key));
            }
        }
        $this->api->respondWithAValueAdded('GET', self::TASK_LIST, 200, self::taskList([self::BOARD], 'weeklyDigest', []));

        $page = $this->get('/admin/task-lists')->assertOk();

        $page->assertSee('Sends to chat in a way this page does not know')->assertDontSee('weeklyDigest');
    }

    public function test_a_task_lists_settings_with_a_posting_the_frontend_does_not_know_show_it_and_carry_it_as_drawn(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView);
        $this->api->respondWithAValueAdded('GET', self::TASK_LIST, 200, self::taskList([self::BOARD], 'weeklyDigest', []));
        $this->api->respond('GET', '/api/v1/roles', 200, self::page([self::role(self::BOARD, 'Board')]));

        $page = $this->get('/admin/task-lists/securityEvents/settings')->assertOk();

        $page->assertSee('This list sends to chat in a way this page does not know.')->assertDontSee('<code>weeklyDigest</code>', false);
        $content = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#name="drawn\[mode\]" value="weeklyDigest"#', $content);
        $this->assertDoesNotMatchRegularExpression('#name="mode" value="\w+"\s+required\s+checked#', $content);
        self::assertNothingInline($page);
    }

    public function test_a_person_who_may_not_manage_task_lists_is_not_offered_them(): void
    {
        $this->holding(PermissionKey::SystemTaskMineEdit, PermissionKey::SystemTaskMineResolve, PermissionKey::SystemTaskMineView);
        $this->api->respond('GET', '/api/v1/taskLists/securityEvents/tasks', 200, self::page([]));

        $this->get('/admin/task-lists/securityEvents')->assertOk()->assertDontSee('href="http://localhost/admin/task-lists/securityEvents/settings"', false)
            ->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Task lists</span>', false);
    }

    public function test_a_task_lists_settings_show_its_roles_ticked_and_where_it_posts_and_are_linked_from_the_task_list(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView, PermissionKey::SystemTaskMineEdit, PermissionKey::SystemTaskMineResolve, PermissionKey::SystemTaskMineView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView);
        $this->api->respond('GET', '/api/v1/taskLists/securityEvents/tasks', 200, self::page([]));
        $this->api->respond('GET', self::TASK_LIST, 200, self::taskList([self::BOARD], 'dailySummary', [['pluginId' => self::PLUGIN, 'destination' => 'adminAlerts']]));
        $this->api->respond('GET', '/api/v1/roles', 200, self::page([self::role(self::HELPERS, 'Helpers'), self::role(self::BOARD, 'Board')]));

        $this->get('/admin/task-lists/securityEvents')->assertSee('href="http://localhost/admin/task-lists/securityEvents/settings"', false);
        $page = $this->get('/admin/task-lists/securityEvents/settings')->assertOk();

        $page->assertSee('Board')->assertSee('+ Add a role');
        $content = (string) $page->getContent();
        $this->assertStringContainsString('<input type="hidden" name="roleIds[]" value="'.self::BOARD.'"', $content, 'Each role that handles it is a pill that sends it.');
        $this->assertStringNotContainsString('name="roleIds[]" value="'.self::HELPERS.'"', $content);
        $this->assertMatchesRegularExpression('#value="dailySummary"\s+required\s+checked#', $content);
        $page->assertSee('value="adminAlerts"', false);
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/roles')[0]['query']['limit']);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_saving_sends_the_roles_ticked_and_the_posting_whole_and_says_so(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $this->api->respond('PATCH', self::TASK_LIST, 200, self::taskList([self::HELPERS, self::BOARD], 'eachItem', []));

        $this->post('/admin/task-lists/securityEvents/settings', ['etag' => self::TAG,
            'roleIds' => [self::HELPERS, self::BOARD],
            'mode' => 'eachItem',
            'destinations' => [
                ['pluginId' => self::PLUGIN, 'destination' => 'adminAlerts'],
                ['pluginId' => '', 'destination' => ''],
                ['pluginId' => self::PLUGIN, 'destination' => 'second destination'],
            ],
        ])->assertRedirect('http://localhost/admin/task-lists/securityEvents/settings')->assertSessionHas('admin.done', 'Settings saved');

        $this->assertSame([
            'roleIds' => [self::BOARD, self::HELPERS],
            'posting' => ['mode' => 'eachItem', 'destinations' => [
                ['pluginId' => self::PLUGIN, 'destination' => 'adminAlerts'],
                ['pluginId' => self::PLUGIN, 'destination' => 'second destination'],
            ]],
        ], $this->api->callsTo('PATCH', self::TASK_LIST)[0]['body']);
    }

    public function test_with_script_off_remove_saves_nothing_and_draws_the_channels_left_with_add_under_them(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $this->api->always('GET', self::TASK_LIST, 200, self::taskList([self::BOARD], 'eachItem', [['pluginId' => self::PLUGIN, 'destination' => 'adminAlerts'], ['pluginId' => self::PLUGIN, 'destination' => 'second destination']]));

        $this->post('/admin/task-lists/securityEvents/settings', ['etag' => self::TAG, 'roleIds' => [self::BOARD], 'mode' => 'eachItem',
            'destinations' => [['pluginId' => self::PLUGIN, 'destination' => 'adminAlerts'], ['pluginId' => self::PLUGIN, 'destination' => 'second destination']], 'mhRepeater' => 'remove destinations 0'])
            ->assertRedirect('http://localhost/admin/task-lists/securityEvents/settings');

        $this->assertSame([], $this->api->callsTo('PATCH', self::TASK_LIST), 'Remove saves nothing.');
        $form = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/admin/task-lists/securityEvents/settings')->assertOk()->getContent());
        $this->assertSame(1, substr_count($form, 'data-testid="sharedPlace"'), 'The channel left.');
        $this->assertStringContainsString('name="destinations[1][destination]" value="second destination"', $form);
        $this->assertStringContainsString('>+ Add channel</button>', $form);
        $this->assertStringNotContainsString('Leave a row empty', $form);
    }

    public function test_no_role_ticked_is_first_confirmed_naming_the_task_list_and_then_takes_it_from_every_role(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $this->api->respond('PATCH', self::TASK_LIST, 200, self::taskList([], 'none', []));
        $drawn = ['roleIds' => [self::BOARD], 'mode' => 'none'];

        $confirm = $this->post('/admin/task-lists/securityEvents/settings', ['etag' => self::TAG, 'mode' => 'none', 'destinations' => [['pluginId' => '', 'destination' => '']], 'drawn' => $drawn])->assertOk();

        $this->assertCount(0, $this->api->callsTo('PATCH', self::TASK_LIST), 'Nothing is sent before the confirm.');
        $confirm->assertSee('data-testid="confirmNoRole"', false)->assertSee('Leave Security events with no role?')->assertSee('nobody will see the tasks in Security events');
        $confirm->assertSee('data-mh-modal-body', false)->assertSee('>Save</button>', false);
        $content = (string) $confirm->getContent();
        $this->assertStringContainsString('<input type="hidden" name="drawn[roleIds][0]" value="'.self::BOARD.'">', $content);
        $this->assertStringContainsString('<input type="hidden" name="noRoleConfirmed" value="1">', $content);
        $this->assertSame(1, substr_count($content, 'name="etag"'), 'The confirm carries the tag the settings were sent with, once.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::TAG).'">', $content);
        self::assertEveryFormCarriesTheToken($confirm);
        self::assertNothingInline($confirm);

        $this->post('/admin/task-lists/securityEvents/settings', ['etag' => self::TAG, 'mode' => 'none', 'destinations' => [['pluginId' => '', 'destination' => '']], 'drawn' => $drawn, 'noRoleConfirmed' => '1'])
            ->assertRedirect('http://localhost/admin/task-lists/securityEvents/settings')->assertSessionHas('admin.done', 'Settings saved');

        $this->assertSame(['roleIds' => []], $this->api->callsTo('PATCH', self::TASK_LIST)[0]['body']);
        $this->assertSame(self::TAG, $this->api->callsTo('PATCH', self::TASK_LIST)[0]['headers']['If-Match'] ?? null);
    }

    public function test_a_task_lists_settings_open_in_the_modal_and_giving_it_to_no_role_is_asked_in_the_same_modal(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $this->api->always('GET', self::TASK_LIST, 200, self::taskList([self::BOARD], 'none', []));
        $this->api->respond('PATCH', self::TASK_LIST, 200, self::taskList([], 'none', []));
        $fromModal = [RespondToModal::HEADER => '1'];
        $drawn = ['roleIds' => [self::BOARD], 'mode' => 'none'];

        $form = (string) $this->get('/admin/task-lists/securityEvents/settings', $fromModal)->assertOk()->getContent();
        $confirm = $this->from('http://localhost/admin/task-lists')->post('/admin/task-lists/securityEvents/settings', ['etag' => self::TAG, 'mode' => 'none', 'drawn' => $drawn], $fromModal);
        $saved = $this->from('http://localhost/admin/task-lists')->post('/admin/task-lists/securityEvents/settings', ['etag' => self::TAG, 'mode' => 'none', 'drawn' => $drawn, 'noRoleConfirmed' => '1'], $fromModal);

        $this->assertSame(1, substr_count($form, 'data-mh-modal-body'));
        $this->assertStringContainsString('data-mh-modal-title="Security events: settings"', $form);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/task-lists" data-mh-modal-close>Cancel</a>', $form);
        $confirm->assertOk()->assertSee('data-mh-modal-title="Leave Security events with no role?"', false);
        $this->assertSame(1, substr_count((string) $confirm->getContent(), 'data-mh-modal-body'), 'The question is drawn in the modal that asked it.');
        $saved->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/task-lists');
        $this->assertCount(1, $this->api->callsTo('PATCH', self::TASK_LIST), 'Only the confirmed form is sent.');
    }

    public function test_a_save_in_the_modal_closes_into_the_page_it_was_opened_from_redrawn(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView, PermissionKey::SystemTaskMineEdit, PermissionKey::SystemTaskMineResolve, PermissionKey::SystemTaskMineView);
        foreach (self::taskListKeys() as $key) {
            $this->api->respond('GET', '/api/v1/taskLists/'.$key, 200, self::taskList([self::BOARD], 'none', [], $key));
        }
        $this->api->always('PATCH', self::TASK_LIST, 200, self::taskList([self::BOARD], 'eachItem', []));
        $this->api->respond('GET', '/api/v1/taskLists/securityEvents/tasks', 200, self::page([]));
        $drawn = ['roleIds' => [self::BOARD], 'mode' => 'none'];
        $sent = ['etag' => self::TAG, 'roleIds' => [self::BOARD], 'mode' => 'eachItem', 'drawn' => $drawn];

        $this->call('POST', '/admin/task-lists/securityEvents/settings', $sent, [], [], InPlace::fromModal('http://localhost/admin/task-lists'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/task-lists');
        $list = (string) $this->get('/admin/task-lists', InPlace::read(ListTaskListSettings::LIST))->assertOk()->getContent();
        $this->call('POST', '/admin/task-lists/securityEvents/settings', $sent, [], [], InPlace::fromModal('http://localhost/admin/task-lists/securityEvents?assigneeId=none'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/task-lists/securityEvents?assigneeId=none');
        $this->call('POST', '/admin/task-lists/securityEvents/settings', $sent, [], [], InPlace::fromModal('http://elsewhere.example/admin/taskLists'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/admin/task-lists/securityEvents/settings');

        $this->assertStringContainsString('data-testid="taskListSettings-securityEvents"', InPlace::part($list, ListTaskListSettings::LIST));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Settings saved</div>', $list);
        $this->assertStringContainsString('data-mh-target="'.ShowTaskList::ITEMS.'"', (string) $this->get('/admin/task-lists/securityEvents')->getContent(), 'The task list\'s own page names its items for the modal.');
    }

    public function test_a_task_list_given_to_no_role_says_nobody_sees_its_items_on_its_settings_and_in_the_list(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        foreach (self::taskListKeys() as $key) {
            $this->api->respond('GET', '/api/v1/taskLists/'.$key, 200, self::taskList('/api/v1/taskLists/'.$key === self::TASK_LIST ? [] : [self::BOARD], 'none', [], $key));
        }
        $this->api->respond('GET', self::TASK_LIST, 200, self::taskList([], 'none', []));

        $list = $this->get('/admin/task-lists')->assertOk();
        $settings = $this->get('/admin/task-lists/securityEvents/settings')->assertOk();

        $this->assertSame(1, substr_count((string) $list->getContent(), 'data-testid="givenToNoRole"'));
        $list->assertSee('No role handles it, so nobody sees its tasks');
        $settings->assertSee('data-testid="givenToNoRole"', false)->assertSee('No role handles Security events, so nobody sees its tasks.');
    }

    public function test_only_a_transport_that_carries_chat_to_a_shared_place_is_offered(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->respond('GET', self::TASK_LIST, 200, self::taskList([self::BOARD], 'none', []));
        $this->api->respond('GET', '/api/v1/plugins', 200, self::page([
            self::transport(self::PLUGIN, 'Sample chat', ['carriesChat', 'postsToDestinations']),
            self::transport('PluginMa', 'Sample email', []),
            self::transport('PluginDi', 'Sample direct chat', ['carriesChat']),
        ]));

        $page = $this->get('/admin/task-lists/securityEvents/settings')->assertOk();

        $page->assertSee('<option value="'.self::PLUGIN.'"', false)->assertSee('Sample chat');
        $page->assertDontSee('PluginMa')->assertDontSee('PluginDi');
    }

    public function test_a_refused_change_comes_back_beside_the_form_in_the_apis_words_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView);
        $this->api->respond('PATCH', self::TASK_LIST, 422, self::refusal('unknownReference', 'A destination must be at a transport that posts to one.', ['posting.destinations.0.pluginId' => 'This transport does not post to a destination.']));
        $this->api->respond('GET', self::TASK_LIST, 200, self::taskList([], 'none', []));
        $this->api->respond('GET', '/api/v1/roles', 200, self::page([self::role(self::HELPERS, 'Helpers')]));

        $this->post('/admin/task-lists/securityEvents/settings', ['etag' => self::TAG, 'roleIds' => [self::HELPERS], 'mhPillShapes' => ['roleIds' => '{"":[["roleIds[]","{id}"]]}'], 'mhPillNames' => ['roleIds' => [self::HELPERS => 'Helpers']], 'mode' => 'eachItem', 'destinations' => [['pluginId' => self::PLUGIN, 'destination' => 'general']]])
            ->assertRedirect('http://localhost/admin/task-lists/securityEvents/settings');
        $page = $this->get('/admin/task-lists/securityEvents/settings');

        $page->assertSee('A destination must be at a transport that posts to one.')->assertSee('data-code="unknownReference"', false);
        $page->assertSee('This transport does not post to a destination.')->assertSee('value="general"', false);
        $content = (string) $page->getContent();
        $this->assertStringContainsString('<input type="hidden" name="roleIds[]" value="'.self::HELPERS.'"', $content, 'The roles come back as they were sent.');
        $this->assertMatchesRegularExpression('#value="eachItem"\s+required\s+checked#', $content);
    }

    public function test_a_refused_place_below_an_emptied_row_is_marked_on_the_row_it_was_typed_in(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $this->api->respond('PATCH', self::TASK_LIST, 422, self::refusal('unknownReference', 'A destination must be at a transport that posts to one.', ['posting.destinations.0.pluginId' => 'This transport does not post to a destination.']));
        $this->api->respond('GET', self::TASK_LIST, 200, self::taskList([self::BOARD], 'eachItem', [['pluginId' => self::PLUGIN, 'destination' => 'adminAlerts']]));

        $this->post('/admin/task-lists/securityEvents/settings', ['etag' => self::TAG, 'roleIds' => [self::BOARD], 'mode' => 'eachItem', 'destinations' => [
            ['pluginId' => '', 'destination' => ''],
            ['pluginId' => 'PluginMa', 'destination' => 'refusedPlace'],
        ]])->assertRedirect('http://localhost/admin/task-lists/securityEvents/settings');
        $page = $this->get('/admin/task-lists/securityEvents/settings');

        $body = $this->api->callsTo('PATCH', self::TASK_LIST)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(['mode' => 'eachItem', 'destinations' => [['pluginId' => 'PluginMa', 'destination' => 'refusedPlace']]], $body['posting'] ?? null);
        $content = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="destination-1-destination" name="destinations\[1\]\[destination\]" value="refusedPlace"#', $content);
        $this->assertDoesNotMatchRegularExpression('#is-invalid" id="destination-0-#', $content);
    }

    public function test_a_task_list_the_api_will_not_show_is_its_refusal_and_an_unknown_key_is_not_found(): void
    {
        $this->holding();
        $this->api->respond('GET', self::TASK_LIST, 403, self::refusal('permissionMissing', 'You may not manage task lists.'));

        $this->get('/admin/task-lists/securityEvents/settings')->assertForbidden()->assertSee('You may not manage task lists.');
        $this->get('/admin/task-lists/noSuchList/settings')->assertNotFound();
        $this->post('/admin/task-lists/noSuchList/settings', ['etag' => self::TAG, 'mode' => 'none'])->assertNotFound();
    }

    /**
     * Every task list's key, from the client's catalogue, since the list page reads each one.
     *
     * @return list<string>
     */
    private static function taskListKeys(): array
    {
        return array_map(static fn (TaskListKey $key): string => $key->value, TaskListKey::cases());
    }

    /**
     * A task list as readTaskList answers it.
     *
     * @param  list<string>  $roleIds  The roles it is given to.
     * @param  string  $mode  How it posts.
     * @param  list<array{pluginId: string, destination: string}>  $destinations  Where.
     * @param  string  $key  Its key.
     * @return array<string, mixed>
     */
    private static function taskList(array $roleIds, string $mode, array $destinations, string $key = 'securityEvents'): array
    {
        return ['key' => $key, 'etag' => '"r786e5442713de84194eb5106e2c2ca3e"', 'count' => 0, 'oldestSince' => null, 'resolvable' => false, 'roleIds' => $roleIds, 'posting' => ['mode' => $mode, 'destinations' => $destinations]];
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
            'abilities' => $abilities, 'settings' => [], 'leastAuthority' => null, 'incomingWebhookUrl' => null, 'listensTo' => [], 'recentFaultCount' => 0,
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
