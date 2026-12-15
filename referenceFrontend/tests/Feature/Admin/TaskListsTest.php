<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\ApiClient\TaskListKey;
use App\Http\Controllers\Admin\TaskLists\ShowTaskList;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Kit\NoPermission;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * A task list's tasks (docs/design.md QUE-2) as one table: what each is about and where it leads, its
 * details, since when or its count, first seen and last seen, its assignee and its notes, assigning,
 * unassigning, resolving and adding a note, with every refusal in the API's words in the item's row, or above
 * the list when the item has left the page; an item of certifications not earned with its class, first day
 * and what is not held, leading to the registration (CERT-5); and the task lists' settings (QUE-3, QUE-4). Each
 * item's form acts in place and redraws the items.
 */
final class TaskListsTest extends AdminTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string ITEM = 'ItemItemItemItemItem01';

    private const string ITEMS = '/api/v1/taskLists/guardianMissing/tasks';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The clock stands still where it is, so a moment an answer carries and the same moment as the page
        // shows it, each built from now, fall in the same minute.
        $this->freezeTime();
    }

    public function test_a_task_lists_page_is_one_table_with_the_six_columns_and_an_item_about_a_person_draws_the_person_link_in_the_first_cell(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::ITEMS, 200, self::page([
            self::item(['assignee' => ['id' => self::THIRD, 'etag' => '"rc540433b74813b46abc80867f4a3f6da"', 'name' => 'Third Person'], 'assignedAt' => self::at('-2 hours'), 'notes' => [
                ['id' => 'NoteNoteNoteNoteNote01', 'etag' => '"r0734639ce62243aafd3fd9f9058cbaf1"', 'by' => ['id' => self::THIRD, 'etag' => '"rc540433b74813b46abc80867f4a3f6da"', 'name' => 'Third Person'], 'at' => self::at('-1 hour'), 'text' => 'Called the <b>family</b>.'],
            ]]),
        ], 'nextItems'));

        $response = $this->get('/admin/taskLists/guardianMissing')->assertOk();

        $response->assertSeeInOrder(['<th scope="col">Task</th>', '<th scope="col">Details</th>', '<th scope="col">Waiting since</th>', '<th scope="col">Assignee</th>', '<th scope="col">Notes</th>', '<span class="visually-hidden">Actions</span>'], false);
        $response->assertDontSee('<th scope="col">Count</th>', false);
        $row = (string) $response->getContent();
        $this->assertMatchesRegularExpression('#<tr id="item-'.self::ITEM.'" data-testid="task">\s*<td[^>]*>\s*<span class="mh-person">.*?<a href="http://localhost/admin/people/'.self::OTHER.'" data-testid="itemPerson">Young Person</a>#s', $row, 'The first cell is the person\'s link.');
        $response->assertSeeInOrder(['data-testid="assignee"', 'Third Person', 'since <time'], false);
        $response->assertSee(self::shown('-2 hours'));
        $this->assertMatchesRegularExpression('/ E[SD]T</', $row, 'A moment names the organization\'s zone, not UTC.');
        $response->assertSee('data-testid="notesLink"', false)->assertSee('1 note</a>', false);
        $response->assertDontSee('Called the', false);
        $response->assertSee('data-testid="assignToMe"', false)->assertSee('data-testid="addNote"', false);
        $response->assertDontSee('data-testid="resolve"', false);
        $response->assertSee('href="http://localhost/admin/taskLists/guardianMissing?cursor=nextItems"', false);
        self::assertEveryFormCarriesTheToken($response);
        self::assertNothingInline($response);
    }

    public function test_the_notes_open_in_a_modal_and_a_note_added_redraws_the_count(): void
    {
        $this->holding();
        $note = static fn (string $id, ?array $by, string $text): array => ['id' => $id, 'etag' => '"r0734639ce62243aafd3fd9f9058cbaf1"', 'by' => $by, 'at' => self::at('-1 hour'), 'text' => $text];
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item(['notes' => [$note('NoteNoteNoteNoteNote01', null, 'Left a <b>message</b>.')]])]));
        $this->api->respond('POST', self::ITEMS.'/'.self::ITEM.'/notes', 201, self::item());
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item(['notes' => [$note('NoteNoteNoteNoteNote01', null, 'Left a message.'), $note('NoteNoteNoteNoteNote02', null, 'Called again.')]])]));
        $taskList = 'http://localhost/admin/taskLists/guardianMissing?assigneeId=none';

        $modal = $this->get('/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/notes?assigneeId=none')->assertOk();
        $this->call('POST', '/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/notes', ['text' => 'Called again.', 'assigneeId' => 'none'], [], [], InPlace::fromModal($taskList))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $taskList);
        $items = InPlace::part((string) $this->get($taskList, InPlace::read(ShowTaskList::ITEMS))->assertOk()->getContent(), ShowTaskList::ITEMS);

        $modal->assertSee('data-mh-modal-body', false)->assertSee('Left a &lt;b&gt;message&lt;/b&gt;.', false)->assertSee(self::shown('-1 hour'));
        $modal->assertSee('Add a note')->assertSee('<input type="hidden" name="assigneeId" value="none">', false);
        $this->assertSame(['assigneeId' => 'none', 'returnTotalSize' => null], ['assigneeId' => $this->api->callsTo('GET', self::ITEMS)[0]['query']['assigneeId'] ?? null, 'returnTotalSize' => $this->api->callsTo('GET', self::ITEMS)[0]['query']['returnTotalSize'] ?? null], 'The item is read from the page of the list it was shown on.');
        $this->assertSame(['text' => 'Called again.'], $this->api->callsTo('POST', self::ITEMS.'/'.self::ITEM.'/notes')[0]['body']);
        $this->assertStringContainsString('2 notes</a>', $items, 'The count is drawn again.');
    }

    public function test_an_item_assigned_to_someone_the_caller_may_not_see_reads_so_and_still_offers_unassign(): void
    {
        $this->holding();
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item(['assignee' => null, 'assignedAt' => self::at('-2 hours')])]));

        $response = $this->get('/admin/taskLists/guardianMissing')->assertOk();

        $response->assertSeeInOrder(['data-testid="assignee"', 'Someone you may not see', 'since <time'], false);
        $response->assertSee(self::shown('-2 hours'));
        $response->assertDontSee('<span class="text-secondary">Unassigned</span>', false);
        $this->assertMatchesRegularExpression('#<button type="submit" class="dropdown-item" formaction="http://localhost/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/unassign" data-testid="unassign">Unassign</button>#', (string) $response->getContent(), 'Unassign is offered, not disabled.');
    }

    public function test_the_assignee_pill_and_sort_are_drawn_on_the_bar_and_asked_of_the_api(): void
    {
        $this->holding();
        $this->api->respond('GET', self::ITEMS, 200, self::page([]));

        $page = $this->get('/admin/taskLists/guardianMissing?assigneeId=none&sort=-since')->assertOk()->assertSee('data-testid="emptyTaskList"', false);

        $this->assertSame(['assigneeId' => 'none', 'sort' => '-since', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::ITEMS)[0]['query']);
        $page->assertSee('>Assignee: Unassigned<', false)->assertSee('value="'.self::ME.'"', false)->assertSee('<span>Me</span>', false)->assertSee('Find a person…');
        $page->assertSee('Newest first')->assertSee('Oldest first');
        $this->get('/admin/taskLists/guardianMissing?assigneeId=maybe&taskListKey=other')->assertStatus(303)->assertRedirect('http://localhost/admin/taskLists/guardianMissing');
    }

    public function test_assign_to_me_and_unassign_act_in_place_and_redraw_the_rows_with_the_assignee(): void
    {
        $this->holding();
        $me = ['id' => self::ME, 'etag' => '"r93c65ed942980dcefabfbd558c903061"', 'name' => 'Me'];
        $this->api->respond('PUT', self::ITEMS.'/'.self::ITEM.'/assignee', 200, self::item(['assignee' => $me, 'assignedAt' => self::at('now')]));
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item(['assignee' => $me, 'assignedAt' => self::at('now')])]));
        $this->api->respond('DELETE', self::ITEMS.'/'.self::ITEM.'/assignee', 200, self::item());
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item()]));
        $page = 'http://localhost/admin/taskLists/guardianMissing?assigneeId=none';

        $this->call('POST', '/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/assignee', ['etag' => self::TAG, 'personId' => self::ME, 'assigneeId' => 'none'], [], [], InPlace::pressed(ShowTaskList::ITEMS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $assigned = InPlace::part((string) $this->get($page, InPlace::read(ShowTaskList::ITEMS))->assertOk()->getContent(), ShowTaskList::ITEMS);
        $this->call('POST', '/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/unassign', ['etag' => self::TAG, 'assigneeId' => 'none'], [], [], InPlace::pressed(ShowTaskList::ITEMS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $unassigned = InPlace::part((string) $this->get($page, InPlace::read(ShowTaskList::ITEMS))->assertOk()->getContent(), ShowTaskList::ITEMS);

        $sent = $this->api->callsTo('PUT', self::ITEMS.'/'.self::ITEM.'/assignee')[0];
        $this->assertSame(['personId' => self::ME], $sent['body']);
        $this->assertSame(self::TAG, $sent['headers']['If-Match'] ?? null, 'It goes with the item\'s tag.');
        $this->assertSame(self::TAG, $this->api->callsTo('DELETE', self::ITEMS.'/'.self::ITEM.'/assignee')[0]['headers']['If-Match'] ?? null);
        $this->assertMatchesRegularExpression('#data-testid="assignee" data-label="Assignee">\s*<span class="mh-person">.*?<a [^>]*>Me</a>#s', $assigned);
        $this->assertStringContainsString('>Unassigned<', $unassigned);
        $this->assertStringNotContainsString('data-testid="done"', $assigned, 'A result in view is the whole answer.');
    }

    public function test_assign_to_sends_the_person_picked_and_draws_a_refusal_in_the_row(): void
    {
        $this->holding(PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item()]));
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('third', 'Third Person')]));
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item()]));
        $this->api->respond('GET', '/api/v1/people', 200, A::list([A::person('third', 'Third Person')]));
        $this->api->respond('PUT', self::ITEMS.'/'.self::ITEM.'/assignee', 422, self::refusal('personDoesNotWorkTaskList', 'That person does not work this list. Choose someone who holds one of its roles.'));
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item()]));

        $find = $this->get('/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/assignee/find?search=Third')->assertOk();
        $this->post('/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/assignee/find', ['search' => 'Third'])->assertOk()->assertSee('data-testid="assignThisPerson"', false);
        $this->assertCount(0, $this->api->callsTo('PUT', self::ITEMS.'/'.self::ITEM.'/assignee'), 'The combobox\'s typing reaches the picker, never the assignment.');
        $this->post('/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/assignee', ['etag' => self::TAG, 'personId' => self::THIRD])->assertStatus(303)->assertRedirect('http://localhost/admin/taskLists/guardianMissing');
        $page = $this->get('/admin/taskLists/guardianMissing')->assertOk();

        $find->assertSee('data-mh-modal-stays', false)->assertSee('Third Person')->assertSee('<input type="hidden" name="personId" value="'.A::id('third').'">', false)->assertSee('data-testid="assignThisPerson"', false);
        $this->assertSame(['personId' => self::THIRD], $this->api->callsTo('PUT', self::ITEMS.'/'.self::ITEM.'/assignee')[0]['body']);
        $page->assertSeeInOrder(['id="item-'.self::ITEM.'"', 'data-code="personDoesNotWorkTaskList"', 'That person does not work this list.'], false);
    }

    public function test_resolve_stands_on_the_task_lists_that_count_repeats_only_acts_in_place_and_removes_the_row(): void
    {
        $this->holding(PermissionKey::SystemLogEntryView);
        $faults = '/api/v1/taskLists/systemFaults/tasks';
        $fault = self::fault('LineLineLineLineLine01');
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item()]));
        $this->api->respond('GET', $faults, 200, self::page([$fault]));
        $this->api->respond('POST', $faults.'/GroupGroupGroupGroup01/resolve', 204, null);
        $this->api->respond('GET', $faults, 200, self::page([]));
        $page = 'http://localhost/admin/taskLists/systemFaults';

        $this->get('/admin/taskLists/guardianMissing')->assertOk()->assertDontSee('data-testid="resolve"', false);
        $before = (string) $this->get($page)->assertOk()->getContent();
        $this->call('POST', '/admin/taskLists/systemFaults/tasks/GroupGroupGroupGroup01/resolve', ['etag' => self::TAG], [], [], InPlace::pressed(ShowTaskList::ITEMS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $after = InPlace::part((string) $this->get($page, InPlace::read(ShowTaskList::ITEMS))->assertOk()->getContent(), ShowTaskList::ITEMS);

        $this->assertMatchesRegularExpression('#<button type="submit" class="btn [^"]*btn-sm[^"]*" formaction="http://localhost/admin/taskLists/systemFaults/tasks/GroupGroupGroupGroup01/resolve" data-testid="resolve">Resolve</button>#', $before);
        $this->assertSame(self::TAG, $this->api->callsTo('POST', $faults.'/GroupGroupGroupGroup01/resolve')[0]['headers']['If-Match'] ?? null);
        $this->assertStringNotContainsString('id="item-GroupGroupGroupGroup01"', $after);
        $this->assertStringContainsString('data-testid="emptyTaskList"', $after);
    }

    public function test_a_task_list_that_counts_repeats_has_first_seen_count_and_last_seen_the_count_leading_to_the_lines_and_an_item_that_came_back_carries_the_mark(): void
    {
        $this->holding(PermissionKey::SystemLogEntryView);
        $fingerprint = str_repeat('ab12', 16);
        $this->api->respond('GET', '/api/v1/taskLists/systemFaults/tasks', 200, self::page([
            self::fault('LineLineLineLineLine01', ['count' => 17, 'fingerprint' => $fingerprint, 'lastSeenAt' => self::at('-2 hours'), 'since' => self::at('-3 days'),
                'lastResolution' => ['by' => ['id' => self::THIRD, 'etag' => '"rc540433b74813b46abc80867f4a3f6da"', 'name' => 'Rowan Steward'], 'byIntegrationKey' => null, 'at' => self::at('-4 days')]]),
        ]));

        $page = $this->get('/admin/taskLists/systemFaults')->assertOk();

        $page->assertSeeInOrder(['<th scope="col">Task</th>', '<th scope="col">Details</th>', '<th scope="col">Count</th>', '<th scope="col">First seen</th>', '<th scope="col">Last seen</th>', '<th scope="col">Assignee</th>'], false);
        $page->assertDontSee('<th scope="col">Waiting since</th>', false);
        $page->assertSee('href="http://localhost/admin/log?fingerprint='.$fingerprint.'" data-testid="itemCountLink">17</a>', false);
        $page->assertSee('Could not reach the chat service: connection timed out')->assertSee('data-testid="itemType">System log<', false);
        $page->assertSeeInOrder(['data-testid="cameBack"', 'Came back', 'resolved', self::shown('-4 days'), 'by Rowan Steward'], false);
        $page->assertSee(self::shown('-3 days'))->assertSee(self::shown('-2 hours'));
    }

    public function test_a_task_list_the_api_will_not_show_is_its_refusal_and_an_unknown_key_is_not_found(): void
    {
        $this->holding();
        $this->api->respond('GET', self::ITEMS, 403, self::refusal('permissionMissing', 'You may not see this list.'));

        $this->get('/admin/taskLists/guardianMissing')->assertForbidden()->assertSee('You may not see this list.');
        $this->get('/admin/taskLists/noSuchList')->assertNotFound();
    }

    public function test_a_refused_note_is_drawn_again_in_the_notes_with_what_was_typed(): void
    {
        $this->holding();
        $this->api->respond('POST', self::ITEMS.'/'.self::ITEM.'/notes', 400, self::refusal('invalidArgument', 'Some of what was entered needs another look.', ['text' => 'A note is at most 2000 characters.']));
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item()]));

        $this->post('/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/notes', ['text' => 'Too long a note'])->assertStatus(303)->assertRedirect('http://localhost/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/notes');
        $notes = $this->get('/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/notes');

        $notes->assertSee('A note is at most 2000 characters.')->assertSee('is-invalid', false)->assertSee('Too long a note');
    }

    public function test_a_refusal_about_an_item_no_longer_on_the_page_is_shown_above_the_list_on_the_page_it_was_sent_from(): void
    {
        $this->holding();
        $this->api->respond('PUT', self::ITEMS.'/'.self::ITEM.'/assignee', 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it.'));
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item(['id' => 'ItemItemItemItemItem02'])]));

        $this->post('/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/assignee', ['etag' => self::TAG, 'personId' => self::ME, 'assigneeId' => 'none', 'cursor' => 'pageTwo'])
            ->assertRedirect('http://localhost/admin/taskLists/guardianMissing?assigneeId=none&cursor=pageTwo');
        $page = $this->get('/admin/taskLists/guardianMissing?assigneeId=none&cursor=pageTwo')->assertOk();

        $this->assertSame(['assigneeId' => 'none', 'cursor' => 'pageTwo', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::ITEMS)[0]['query']);
        $page->assertSee('data-testid="itemGone"', false)->assertSee('Someone changed this since you opened it.');
        $page->assertSee('<input type="hidden" name="cursor" value="pageTwo">', false);
    }

    public function test_a_rows_acts_go_with_the_items_own_tag_and_a_change_since_is_drawn_in_place_with_the_row_keeping_the_tag_it_sent(): void
    {
        $this->holding();
        $drawn = '"rbdbebf6107209840179ef679fe4c8dc6"';
        $page = 'http://localhost/admin/taskLists/guardianMissing';
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item()]));
        $this->api->respond('PUT', self::ITEMS.'/'.self::ITEM.'/assignee', 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', self::ITEMS, 200, self::page([self::item(['etag' => '"r0000000000000000000000000000beef"'])]));

        $first = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ShowTaskList::ITEMS);
        $this->call('POST', '/admin/taskLists/guardianMissing/tasks/'.self::ITEM.'/assignee', ['etag' => $drawn, 'personId' => self::ME], [], [], InPlace::pressed(ShowTaskList::ITEMS, $page))->assertRedirect($page);
        $items = InPlace::part((string) $this->get($page, InPlace::read(ShowTaskList::ITEMS))->assertOk()->getContent(), ShowTaskList::ITEMS);

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($drawn).'">', $first);
        $this->assertSame($drawn, $this->api->callsTo('PUT', self::ITEMS.'/'.self::ITEM.'/assignee')[0]['headers']['If-Match'] ?? null, 'Assigning goes with the item\'s tag.');
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $items);
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($drawn).'">', $items, 'The row keeps the tag it sent.');
    }

    public function test_an_item_about_a_record_leads_to_the_screen_that_fixes_it_for_a_person_who_may_open_it(): void
    {
        $this->holding(PermissionKey::SystemIntegrationKeyView, PermissionKey::SystemLogEntryView, PermissionKey::SystemJobView, PermissionKey::SystemScheduledJobView, PermissionKey::SystemWebhookDeliveryView);
        $faults = '/api/v1/taskLists/systemFaults/tasks';
        $about = static fn (string $type, string $id): array => self::item(['id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'taskListKey' => 'systemFaults', 'record' => ['type' => $type, 'id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"'], 'person' => null]);
        $this->api->respond('GET', $faults, 200, self::page([
            $about('integrationKey', 'KeyKeyKeyKeyKeyKeyKey01'),
            $about('logEntry', 'LineLineLineLineLine01'),
            $about('jobQueueItem', 'JobJobJobJobJobJobJob01'),
            $about('scheduledJobRun', 'RunRunRunRunRunRunRun01'),
            $about('webhookDelivery', 'DeliveryDeliveryDeli01'),
            $about('pluginFault', 'FaultFaultFaultFault01'),
        ]));

        $page = $this->get('/admin/taskLists/systemFaults')->assertOk();

        $page->assertSee('href="http://localhost/admin/keys/KeyKeyKeyKeyKeyKeyKey01"', false);
        $page->assertSee('href="http://localhost/admin/log?id=LineLineLineLineLine01"', false);
        $page->assertSee('href="http://localhost/admin/jobs/queue"', false);
        $page->assertDontSee('/admin/jobs/queue?state=failed', false);
        $page->assertSee('href="http://localhost/admin/jobs/runs?state=failed"', false);
        $page->assertSee('href="http://localhost/admin/webhookDeliveries/DeliveryDeliveryDeli01"', false);
        $page->assertDontSee('href="http://localhost/admin/plugins', false);
        $this->assertSame(5, substr_count((string) $page->getContent(), 'data-testid="itemLeadsTo"'), 'A plugin fault leads nowhere for a person who may not see plugins.');
    }

    public function test_an_item_about_a_payment_with_no_member_is_headed_unmatched_payment(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/taskLists/systemFaults/tasks', 200, self::page([
            self::item(['id' => 'PaymentPaymentPaymen01', 'taskListKey' => 'systemFaults', 'record' => ['type' => 'heldPayment', 'id' => 'PaymentPaymentPaymen01', 'etag' => '"rfb0cf004d73155e871a80230cb1444bf"'], 'person' => null]),
        ]));

        $page = $this->get('/admin/taskLists/systemFaults')->assertOk();

        $page->assertSeeInOrder(['id="item-PaymentPaymentPaymen01"', 'data-testid="itemTitle">Unmatched payment</span>'], false);
    }

    public function test_an_item_of_certifications_not_earned_names_the_class_its_first_day_and_what_is_not_held_and_opens_the_registration(): void
    {
        $this->holding(PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsSessionWaitlistEntryView, PermissionKey::EventsRosterView);
        $registrationId = 'RegistrationRegistrat01';
        $sessionId = 'EventEventEventEventEv01';
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(9)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/taskLists/certificationNotEarned/tasks', 200, self::page([
            self::item(['taskListKey' => 'certificationNotEarned', 'record' => ['type' => 'registration', 'id' => $registrationId, 'etag' => '"r7975b57bcbc84d36eed2dac49a3c2077"']]),
        ]));
        $this->api->respond('GET', '/api/v1/registrations/'.$registrationId, 200, [
            'id' => $registrationId,
            'etag' => '"r7975b57bcbc84d36eed2dac49a3c2077"', 'session' => ['id' => $sessionId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"', 'name' => 'Router Table'], 'person' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Young Person'], 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => C::money(2000), 'invoiceId' => null, 'withoutCharge' => false, 'reason' => null,
            'createdAt' => self::at('-3 days'), 'confirmedAt' => self::at('-3 days'), 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => true, 'sessionStartsAt' => $starts->format('Y-m-d\TH:i:s\Z'), 'mayCancelUntil' => $starts->format('Y-m-d\TH:i:s\Z'), 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null,
            'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'sessionReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
        ]);
        $this->api->respond('GET', '/api/v1/sessions/'.$sessionId, 200, [...C::session('router', 'Router Table', $starts), 'id' => $sessionId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"',
            'requiredCertifications' => [['id' => 'CertificationSafety0001', 'etag' => '"r65ca81ffbbfc5efa381df51914e0bc25"', 'name' => 'Wood Shop Safety'], ['id' => 'CertificationOrient0001', 'etag' => '"rdb64bd3e1ba26d985cfcd7637726ef59"', 'name' => 'Shop Orientation']]]);
        $this->api->respond('GET', '/api/v1/people/'.self::OTHER.'/certificationHoldings', 200, A::list([[
            'id' => 'HoldingHoldingHolding01',
            'etag' => '"r28705c4dbee13fa0e1b739d107992c29"', 'person' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Young Person'], 'certification' => ['id' => 'CertificationOrient0001', 'etag' => '"rdb64bd3e1ba26d985cfcd7637726ef59"', 'name' => 'Shop Orientation'],
            'state' => 'current', 'validFrom' => CarbonImmutable::now('UTC')->subYear()->format('Y-m-d'), 'validUntil' => null, 'renewableFrom' => null, 'renewableUntil' => null,
            'documents' => [], 'area' => null, 'lastGrant' => ['id' => 'GrantGrantGrantGrant01', 'etag' => '"r9f0fefd2feda74b8ee20d05dac5b4528"', 'method' => 'hand', 'grantedBy' => null, 'note' => null, 'grantedAt' => self::at('-1 year'), 'periodStartsOn' => CarbonImmutable::now('UTC')->subYear()->format('Y-m-d'), 'sourceSession' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'neededBy' => [], 'createdAt' => self::at('-1 year'), 'updatedAt' => self::at('-1 year'),
        ]]));

        $page = $this->get('/admin/taskLists/certificationNotEarned')->assertOk();

        $page->assertSeeInOrder(['Certifications not earned', 'Young Person',
            'data-testid="itemRegistration">Router Table, '.$starts->format('l, F j').'. Needs Wood Shop Safety.</span>',
            'href="http://localhost/admin/sessions/'.$sessionId.'#registrant-'.$registrationId.'" data-testid="itemLeadsTo">The registration</a>'], false);
        $page->assertDontSee('Needs Wood Shop Safety, Shop Orientation');
    }

    public function test_an_item_of_requests_from_instructors_says_what_was_asked_of_which_class_and_opens_the_request(): void
    {
        $this->holding(PermissionKey::EventsSessionChangeRequestView, PermissionKey::EventsSessionChangeRequestMineView);
        $requestId = 'RequestRequestRequest01';
        $sessionId = 'EventEventEventEventEv01';
        $starts = CarbonImmutable::now('UTC')->startOfDay()->addDays(9)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/taskLists/instructorRequests/tasks', 200, self::page([
            self::item(['taskListKey' => 'instructorRequests', 'record' => ['type' => 'sessionChangeRequest', 'id' => $requestId, 'etag' => '"r89519367f49e4ac666ea769fd9ffbe38"'], 'person' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Sample Teacher']]),
        ]));
        $this->api->respond('GET', '/api/v1/sessionChangeRequests/'.$requestId, 200, [
            'id' => $requestId,
            'etag' => '"r89519367f49e4ac666ea769fd9ffbe38"', 'session' => ['id' => $sessionId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"', 'name' => 'Router Table'], 'requestedBy' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Sample Teacher'], 'type' => 'cancel',
            'reason' => 'Too few registered.', 'state' => 'pending', 'automatic' => false, 'createdAt' => self::at('-1 day'),
        ]);
        $this->api->respond('GET', '/api/v1/sessions/'.$sessionId, 200, [...C::session('router', 'Router Table', $starts), 'id' => $sessionId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"']);

        $page = $this->get('/admin/taskLists/instructorRequests')->assertOk();

        $page->assertSeeInOrder(['Requests from instructors', 'Sample Teacher',
            'data-testid="itemRegistration">Asked to cancel Router Table, '.$starts->format('l, F j').'.</span>',
            'href="http://localhost/admin/sessions/'.$sessionId.'/changeRequests/'.$requestId.'?from='.rawurlencode('/admin/taskLists/instructorRequests').'" data-testid="itemLeadsTo">The request</a>'], false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/sessionChangeRequests'), 'The request is read by itself, and no list is paged for it.');
    }

    public function test_an_item_of_attendance_due_names_the_class_its_first_day_and_who_teaches_it_and_opens_its_attendance(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $sessionId = 'EventEventEventEventEv01';
        $starts = CarbonImmutable::now('UTC')->startOfDay()->subDays(4)->setTime(14, 0);
        $this->api->respond('GET', '/api/v1/taskLists/attendanceDue/tasks', 200, self::page([
            self::item(['taskListKey' => 'attendanceDue', 'record' => ['type' => 'event', 'id' => $sessionId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"'], 'person' => null]),
        ]));
        $this->api->respond('GET', '/api/v1/sessions/'.$sessionId, 200, [...C::session('router', 'Router Table', $starts), 'id' => $sessionId, 'etag' => '"ra22c833f1990ce1c3c37b9c5afbc8711"',
            'instructors' => [['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Sample Teacher', 'photoUrl' => null]]]);

        $page = $this->get('/admin/taskLists/attendanceDue')->assertOk();

        $page->assertSeeInOrder(['Attendance due',
            'href="http://localhost/admin/sessions/'.$sessionId.'/attendance" data-testid="itemLeadsTo">A class whose attendance is due</a>',
            'data-testid="itemRegistration">Router Table, '.$starts->format('l, F j').'. Taught by Sample Teacher.</span>'], false);
    }

    public function test_a_plugins_fault_leads_to_its_plugin_and_the_backup_watchs_line_to_backups(): void
    {
        $this->holding(PermissionKey::SystemLogEntryView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemBackupView);
        $faults = '/api/v1/taskLists/systemFaults/tasks';
        $about = static fn (string $type, string $id, array $fields): array => self::item(['id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'taskListKey' => 'systemFaults', 'record' => ['type' => $type, 'id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"'], 'person' => null, ...$fields]);
        $this->api->respond('GET', $faults, 200, self::page([
            $about('pluginFault', 'FaultFaultFaultFault01', ['pluginId' => 'PluginTestTestTestTes01']),
            $about('logEntry', 'LineLineLineLineLine01', ['staleBackup' => true]),
            $about('logEntry', 'LineLineLineLineLine02', ['staleBackup' => false]),
        ]));

        $page = $this->get('/admin/taskLists/systemFaults')->assertOk();

        $page->assertSee('href="http://localhost/admin/plugins/PluginTestTestTestTes01" data-testid="itemLeadsTo"', false);
        $page->assertSee('href="http://localhost/admin/backups"', false);
        $page->assertDontSee('href="http://localhost/admin/log?id=LineLineLineLineLine01"', false);
        $page->assertSee('href="http://localhost/admin/log?id=LineLineLineLineLine02"', false);
    }

    public function test_a_security_events_item_says_what_was_refused_against_what_and_how_often_and_leads_to_its_own_page(): void
    {
        $this->holding(PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView);
        $events = '/api/v1/taskLists/securityEvents/tasks';
        $event = static fn (string $id, array $details): array => self::item(['id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'taskListKey' => 'securityEvents', 'record' => ['type' => 'securityEvent', 'id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"'], 'person' => null, 'securityEvent' => $details]);
        $this->api->respond('GET', $events, 200, self::page([
            $event('EventEventEventEvent01', ['type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'count' => 14, 'subject' => '192.0.2.10']),
            $event('EventEventEventEvent02', ['type' => 'wrongPassword', 'rateLimitClass' => null, 'countedBy' => null, 'count' => 1, 'subject' => null]),
        ]));

        $page = $this->get('/admin/taskLists/securityEvents')->assertOk();

        $page->assertSee('Too many attempts, 14 times')->assertSee('Sign in, per IP address')->assertSee('<code>192.0.2.10</code>', false);
        $page->assertSee('Wrong passwords from one IP address, once')->assertSee('Not shown to you');
        $page->assertSee('href="http://localhost/admin/taskLists/securityEvents/events/EventEventEventEvent01"', false);
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="itemLeadsTo"'));
        $this->assertStringNotContainsString('href="http://localhost/admin/limits" data-testid="itemLeadsTo"', (string) $page->getContent());
        self::assertNothingInline($page);
    }

    public function test_a_security_events_item_leads_nowhere_for_a_person_who_may_not_see_the_rate_limits(): void
    {
        $this->holding();
        $this->api->respond('GET', '/api/v1/taskLists/securityEvents/tasks', 200, self::page([
            self::item(['id' => 'EventEventEventEvent01', 'taskListKey' => 'securityEvents', 'record' => ['type' => 'securityEvent', 'id' => 'EventEventEventEvent01', 'etag' => '"r5e016d2b1e04cc76999d6001786662e4"'], 'person' => null,
                'securityEvent' => ['type' => 'badCredential', 'rateLimitClass' => null, 'countedBy' => null, 'count' => 20, 'subject' => null]]),
        ]));

        $page = $this->get('/admin/taskLists/securityEvents')->assertOk();

        $page->assertSee('A sign-in or key that was not accepted, 20 times')->assertSee('Not shown to you');
        $page->assertDontSee('data-testid="itemLeadsTo"', false);
    }

    public function test_a_security_event_counted_for_a_sign_in_address_shows_the_fingerprint_the_api_gives(): void
    {
        $this->holding(PermissionKey::SystemSecurityEventView);
        $this->api->respond('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, [
            'id' => 'EventEventEventEvent01',
            'etag' => '"r5e016d2b1e04cc76999d6001786662e4"', 'type' => 'wrongPasswordForAddress', 'rateLimitClass' => null, 'countedBy' => null,
            'subject' => 'address:5f0c1e2d3b4a', 'count' => 31, 'firstCountedAt' => self::at('-2 hours'), 'lastCountedAt' => self::at('-1 hour'),
        ]);

        $page = $this->get('/admin/taskLists/securityEvents/events/EventEventEventEvent01')->assertOk();

        $page->assertSee('<code>address:5f0c1e2d3b4a</code>', false)->assertSee('data-testid="count">31<', false);
        $page->assertDontSee('href="http://localhost/admin/limits/blocked"', false);
    }

    public function test_a_security_event_is_read_by_its_id_and_leads_a_holder_of_blocking_to_the_blocked_addresses(): void
    {
        $this->holding(PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView, PermissionKey::SystemBlockedAddressCreate, PermissionKey::SystemBlockedAddressDelete);
        $this->api->respond('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, [
            'id' => 'EventEventEventEvent01',
            'etag' => '"r5e016d2b1e04cc76999d6001786662e4"', 'type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'subject' => '192.0.2.10',
            'count' => 14, 'firstCountedAt' => self::at('-3 hours'), 'lastCountedAt' => self::at('-1 hour'),
        ]);
        $this->api->respond('GET', '/api/v1/securityEvents/EventEventEventEvent02', 404, self::refusal('notFound', 'There is no such security event.'));

        $page = $this->get('/admin/taskLists/securityEvents/events/EventEventEventEvent01')->assertOk();
        $gone = $this->get('/admin/taskLists/securityEvents/events/EventEventEventEvent02');

        $page->assertSee('<code>192.0.2.10</code>', false)->assertSee(self::shown('-3 hours'))->assertSee(self::shown('-1 hour'));
        $page->assertSee('href="http://localhost/admin/limits/blocked"', false);
        $page->assertHeader('Cache-Control', 'no-store, private');
        self::assertNothingInline($page);
        $gone->assertNotFound()->assertSee('There is no such security event.');
    }

    public function test_a_security_event_draws_the_blocked_addresses_disabled_for_a_person_who_may_not_block(): void
    {
        $event = [
            'id' => 'EventEventEventEvent01',
            'etag' => '"r5e016d2b1e04cc76999d6001786662e4"', 'type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'subject' => '192.0.2.10',
            'count' => 14, 'firstCountedAt' => self::at('-3 hours'), 'lastCountedAt' => self::at('-1 hour'),
        ];
        $this->holding(PermissionKey::SystemSecurityEventView);
        $this->api->respond('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, $event);

        $page = $this->get('/admin/taskLists/securityEvents/events/EventEventEventEvent01')->assertOk();

        self::assertControlDisabled($page, 'blockedAddresses');
        $page->assertDontSee('href="http://localhost/admin/limits/blocked"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/taskLists/securityEvents/events/EventEventEventEvent01', [PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView], function () use ($event): void {
            $this->api->respond('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, $event);
        });
    }

    public function test_a_security_event_stands_under_the_head_with_back_alone_to_its_task_list_and_no_save(): void
    {
        $this->holding(PermissionKey::SystemBlockedAddressView, PermissionKey::SystemSecurityEventView);
        $this->api->respond('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, self::securityEvent());

        $html = (string) $this->get('/admin/taskLists/securityEvents/events/EventEventEventEvent01')->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('data-testid="recordHead"', $head);
        $this->assertStringContainsString('href="http://localhost/admin/taskLists/securityEvents" title="Back to Security events" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="destination"', $head, 'No list holds security events, so the head draws Back alone.');
        $this->assertStringContainsString('href="http://localhost/admin/limits/blocked"', $head, 'The way to the blocked addresses stands where Save would.');
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A security event has no field of its own, so no Save.');
        $this->assertStringNotContainsString('data-testid="more"', $head, 'A security event has no act of its own for More.');
        $this->assertStringNotContainsString('data-testid="sectionLinks"', $head, 'One section, so no links.');
        $this->assertSame(1, substr_count($html, 'What happened, and how often'), 'The one section is its card, with one heading.');
        $this->assertMatchesRegularExpression('#data-testid="eventFacts".*>Limit<.*data-testid="subject"><code>192\.0\.2\.10</code>.*data-testid="count">14<#s', $html);
    }

    public function test_a_security_events_back_leads_to_the_admin_page_it_was_opened_from_and_never_elsewhere(): void
    {
        $this->holding(PermissionKey::SystemSecurityEventView);
        foreach (range(1, 5) as $read) {
            $this->api->respond('GET', '/api/v1/securityEvents/EventEventEventEvent01', 200, self::securityEvent());
        }
        $page = '/admin/taskLists/securityEvents/events/EventEventEventEvent01';
        $person = '/admin/people/'.self::OTHER.'?section=history';
        $taskList = '/admin/taskLists/securityEvents?cursor=abc';

        $this->withHeader('referer', 'http://localhost'.$person)->get($page)
            ->assertStatus(303)->assertRedirect('http://localhost'.$page.'?'.ListUrl::FIELD.'='.rawurlencode($person));
        $this->withHeader('referer', '');
        $fromPerson = InPlace::part((string) $this->get($page.'?'.ListUrl::FIELD.'='.rawurlencode($person))->assertOk()->getContent(), 'eventHead');
        $fromTaskList = InPlace::part((string) $this->get($page.'?'.ListUrl::FIELD.'='.rawurlencode($taskList))->assertOk()->getContent(), 'eventHead');
        $untrusted = [];
        foreach (['https://elsewhere.example.org/admin/people', '//elsewhere.example.org/admin/people', '/portal/profile'] as $from) {
            $untrusted[$from] = InPlace::part((string) $this->get($page.'?'.ListUrl::FIELD.'='.rawurlencode($from))->assertOk()->getContent(), 'eventHead');
        }

        $this->assertStringContainsString('href="'.e($person).'" title="Back to '.OpenedFrom::ELSEWHERE.'" data-testid="back"', $fromPerson);
        $this->assertStringContainsString('href="'.e($taskList).'" title="Back to Security events" data-testid="back"', $fromTaskList);
        foreach ($untrusted as $from => $head) {
            $this->assertStringContainsString('href="http://localhost/admin/taskLists/securityEvents" title="Back to Security events" data-testid="back"', $head, "{$from} is not believed as the way back.");
            $this->assertStringNotContainsString('href="'.e($from).'"', $head);
        }
    }

    public function test_a_holder_of_the_task_lists_settings_is_led_to_them_from_the_task_list(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $this->api->respond('GET', self::ITEMS, 200, self::page([]));

        $this->get('/admin/taskLists/guardianMissing')->assertSee('href="http://localhost/admin/taskLists/guardianMissing/settings"', false);
    }

    public function test_the_task_lists_settings_are_not_offered_to_a_person_who_may_not_manage_them(): void
    {
        $this->holding(PermissionKey::SystemTaskMineEdit, PermissionKey::SystemTaskMineResolve, PermissionKey::SystemTaskMineView);
        $this->api->respond('GET', self::ITEMS, 200, self::page([]));

        $page = $this->get('/admin/taskLists/guardianMissing')->assertOk()->assertDontSee('/settings"', false)->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Task lists</span>', false);
        self::assertControlDisabled($page, 'listSettings');
        $this->assertControlsDisabledNotLeftOut('/admin/taskLists/guardianMissing', [PermissionKey::SystemTaskMineEdit, PermissionKey::SystemTaskMineResolve, PermissionKey::SystemTaskMineView], function (): void {
            $this->api->respond('GET', self::ITEMS, 200, self::page([]));
        });
    }

    public function test_every_task_lists_settings_are_listed_from_the_catalogue_for_a_holder_who_works_none(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        foreach (array_diff(array_map(static fn (TaskListKey $key): string => $key->value, TaskListKey::cases()), ['securityEvents', 'disputes']) as $key) {
            $this->api->respond('GET', '/api/v1/taskLists/'.$key, 200, self::taskList($key, ['roleIds' => ['RoleRoleRoleRoleRole01']]));
        }
        $this->api->respond('GET', '/api/v1/taskLists/securityEvents', 403, self::refusal('secondFactorNeeded', 'Give your second factor again.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);
        $this->api->respond('GET', '/api/v1/taskLists/disputes', 404, self::refusal('notFound', 'There is no such list.'));

        $page = $this->get('/admin/taskLists')->assertOk();

        $page->assertDontSee('/admin/taskLists/disputes/settings', false)->assertDontSee('There is no such list.');

        $page->assertSee('<span class="nav-link-title">Task lists</span>', false);
        $page->assertSee('href="http://localhost/admin/taskLists/goneQuiet">Gone quiet</a>', false)->assertSee('goneQuiet/settings" data-mh-modal="" data-mh-target="taskListsList">Settings', false)->assertSee('Handled by 1 role')->assertSee('Sends nothing to chat');
        $page->assertSee('Give your second factor again.')
            ->assertSee('data-testid="confirmDialog"', false)->assertSee('href="#confirmDialog"', false);
        self::assertNothingInline($page);
    }

    public function test_a_task_lists_settings_show_its_roles_and_posting_and_send_only_what_was_changed(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $path = '/api/v1/taskLists/guardianMissing';
        $this->api->always('GET', $path, 200, self::taskList('guardianMissing', ['roleIds' => ['RoleRoleRoleRoleRole01']]));
        $this->api->respond('GET', '/api/v1/roles', 200, self::page([self::role('RoleRoleRoleRoleRole01', 'Membership'), self::role('RoleRoleRoleRoleRole02', 'Board member')]));
        $this->api->respond('GET', '/api/v1/plugins', 200, self::page([self::transport('ChatChatChatChatChat01', 'Sample chat')]));
        $this->api->respond('PATCH', $path, 200, self::taskList('guardianMissing'));
        $drawn = ['roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'none'];

        $page = $this->get('/admin/taskLists/guardianMissing/settings')->assertOk();
        $this->post('/admin/taskLists/guardianMissing/settings', ['etag' => self::TAG, 'roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'none', 'destinations' => [['pluginId' => '', 'destination' => '']], 'drawn' => $drawn])
            ->assertSessionHas('admin.done', 'Nothing changed');
        $this->post('/admin/taskLists/guardianMissing/settings', ['etag' => self::TAG, 'roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'dailySummary', 'destinations' => [['pluginId' => 'ChatChatChatChatChat01', 'destination' => 'adminChannel'], ['pluginId' => '', 'destination' => '']], 'drawn' => $drawn])
            ->assertRedirect('http://localhost/admin/taskLists/guardianMissing/settings')->assertSessionHas('admin.done', 'Settings saved');

        $this->assertStringContainsString('<input type="hidden" name="roleIds[]" value="RoleRoleRoleRoleRole01"', (string) $page->getContent());
        $page->assertSee('Membership')->assertSee('Sample chat')->assertSee('name="drawn[mode]" value="none"', false);
        $this->assertSame(['capability' => 'messageTransportInterface', 'state' => 'inUse', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/plugins')[0]['query']);
        $this->assertCount(1, $this->api->callsTo('PATCH', $path));
        $this->assertSame(['posting' => ['mode' => 'dailySummary', 'destinations' => [['pluginId' => 'ChatChatChatChatChat01', 'destination' => 'adminChannel']]]], $this->api->callsTo('PATCH', $path)[0]['body'], 'The roles, not changed, are not sent.');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_a_task_lists_settings_draw_the_roles_and_chat_services_disabled_where_they_may_not_be_listed_and_a_save_keeps_them(): void
    {
        $path = '/api/v1/taskLists/guardianMissing';
        $taskList = self::taskList('guardianMissing', ['roleIds' => ['RoleRoleRoleRoleRole01'], 'posting' => ['mode' => 'eachItem', 'destinations' => [['pluginId' => 'ChatChatChatChatChat01', 'destination' => 'adminChannel']]]]);
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $this->api->always('GET', $path, 200, $taskList);

        $page = $this->get('/admin/taskLists/guardianMissing/settings')->assertOk();

        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#name="roleIds\[\]" value="RoleRoleRoleRoleRole01"\s+disabled#', $html, 'The role is drawn as a pill that cannot be removed.');
        $page->assertSee('<input type="hidden" name="roleIds[]" value="RoleRoleRoleRoleRole01">', false);
        $this->assertMatchesRegularExpression('#id="destination-0-pluginId" name="destinations\[0\]\[pluginId\]"[^>]*disabled aria-describedby="destination-0-pluginId-hint"#', $html, 'The chat service is drawn disabled.');
        $this->assertStringContainsString('value="add destinations" formnovalidate data-mh-repeater-add disabled aria-describedby="transportsNoPermission">+ Add channel</button>', $html, 'Add is drawn disabled.');
        $page->assertSee('<p class="form-hint" id="transportsNoPermission">'.NoPermission::WORDS.'</p>', false);
        $page->assertSee('<input type="hidden" name="destinations[0][pluginId]" value="ChatChatChatChatChat01">', false);
        $this->post('/admin/taskLists/guardianMissing/settings', ['etag' => self::TAG,
            'roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'eachItem', 'destinations' => [['pluginId' => 'ChatChatChatChatChat01', 'destination' => 'adminChannel'], ['pluginId' => '', 'destination' => '']],
            'drawn' => ['roleIds' => ['RoleRoleRoleRoleRole01'], 'mode' => 'eachItem', 'destinations' => [['pluginId' => 'ChatChatChatChatChat01', 'destination' => 'adminChannel']]],
        ])->assertSessionHas('admin.done', 'Nothing changed');
        $this->assertCount(0, $this->api->callsTo('PATCH', $path));
        $this->assertControlsDisabledNotLeftOut('/admin/taskLists/guardianMissing/settings', [PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView], function () use ($path, $taskList): void {
            $this->api->always('GET', $path, 200, $taskList);
            $this->api->respond('GET', '/api/v1/roles', 200, self::page([self::role('RoleRoleRoleRoleRole01', 'Membership')]));
            $this->api->respond('GET', '/api/v1/plugins', 200, self::page([self::transport('ChatChatChatChatChat01', 'Sample chat')]));
        });
    }

    public function test_a_task_lists_settings_change_the_api_refuses_comes_back_in_its_words_with_what_was_chosen(): void
    {
        $this->holding(PermissionKey::SystemTaskListEdit, PermissionKey::SystemTaskListView);
        $path = '/api/v1/taskLists/unreachable';
        $this->api->always('GET', $path, 200, self::taskList('unreachable', ['roleIds' => ['RoleRoleRoleRoleRole01']]));
        $this->api->respond('PATCH', $path, 422, self::refusal('unknownReference', 'One of the roles is not on record.', ['roleIds.1' => 'No such role.']));

        $this->post('/admin/taskLists/unreachable/settings', ['etag' => self::TAG, 'roleIds' => ['RoleRoleRoleRoleRole01', 'NoRoleNoRoleNoRoleNo01'], 'mode' => 'eachItem'])->assertRedirect('http://localhost/admin/taskLists/unreachable/settings');
        $page = $this->get('/admin/taskLists/unreachable/settings')->assertOk();

        $this->assertSame(['roleIds' => ['NoRoleNoRoleNoRoleNo01', 'RoleRoleRoleRoleRole01'], 'posting' => ['mode' => 'eachItem', 'destinations' => []]], $this->api->callsTo('PATCH', $path)[0]['body']);
        $page->assertSee('One of the roles is not on record.')->assertSee('data-code="unknownReference"', false);
        $this->assertMatchesRegularExpression('#value="eachItem"\s+required\s+checked#', (string) $page->getContent());
        $page->assertSee('id="taskListSettings-roleIds-hint">'.NoPermission::WORDS.'</div>', false);
        $this->assertMatchesRegularExpression('#name="roleIds\[\]" value="RoleRoleRoleRoleRole01"\s+disabled#', (string) $page->getContent(), 'A role the person may not see is drawn as a pill that cannot be removed.');
        $page->assertSee('<input type="hidden" name="roleIds[]" value="RoleRoleRoleRoleRole01">', false);
        $page->assertSee('data-mh-modal-refusal', false);
        $this->post('/admin/taskLists/unreachable/settings', ['etag' => self::TAG, 'mode' => 'often'])->assertSessionHas('admin.refusal.fields', ['posting.mode' => 'Choose what the list sends to chat.']);
        $this->assertCount(1, $this->api->callsTo('PATCH', $path));
    }

    public function test_a_task_lists_settings_the_api_will_not_read_are_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemTaskMineEdit, PermissionKey::SystemTaskMineResolve, PermissionKey::SystemTaskMineView);
        $this->api->respond('GET', '/api/v1/taskLists/goneQuiet', 403, self::refusal('permissionMissing', 'You may not change task lists.'));

        $this->get('/admin/taskLists/goneQuiet/settings')->assertForbidden()->assertSee('You may not change task lists.')->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">Task lists</span>', false);
        $this->get('/admin/taskLists/noSuchList/settings')->assertNotFound();
    }

    /**
     * A task list as readTaskList answers it.
     *
     * @param  string  $key  Its key.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function taskList(string $key, array $fields = []): array
    {
        return ['key' => $key, 'etag' => '"raa5b854da4298aa921fdaa22d874d7a7"', 'count' => 0, 'oldestSince' => null, 'resolvable' => false, 'roleIds' => [], 'posting' => ['mode' => 'none', 'destinations' => []], ...$fields];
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
        return ['id' => $id, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'name' => $name, 'permissions' => [], 'needsCertifications' => [], 'createdAt' => self::at('-10 days'), 'updatedAt' => self::at('-9 days')];
    }

    /**
     * A message transport as listPlugins answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function transport(string $id, string $name): array
    {
        return PluginAnswers::withSettings([
            'id' => $id,
            'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"', 'name' => $name, 'capability' => 'messageTransportInterface', 'interfaceVersion' => '1', 'accessRuleVersion' => null, 'state' => 'inUse', 'fits' => true, 'unfitReason' => null, 'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => ['carriesChat', 'postsToDestinations'], 'settings' => [], 'leastAuthority' => null, 'incomingWebhookUrl' => null, 'listensTo' => [], 'recentFaultCount' => 0,
        ]);
    }

    /**
     * A task about a person, as the API answers it.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function item(array $fields = []): array
    {
        return [
            'id' => self::ITEM,
            'etag' => '"rbdbebf6107209840179ef679fe4c8dc6"',
            'taskListKey' => 'guardianMissing',
            'record' => ['type' => 'person', 'id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"'],
            'person' => ['id' => self::OTHER, 'etag' => '"r064b4dde4d7f4c073306e739e0b8ee44"', 'name' => 'Young Person'],
            'since' => self::at('-1 day'),
            'assignee' => null,
            'assignedAt' => null,
            'notes' => [],
            'securityEvent' => null,
            'pluginId' => null,
            'staleBackup' => null,
            'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
            'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null,
            ...$fields,
        ];
    }

    /**
     * An item of the system faults task list, the group of the repeats of one logged error, as the API answers it.
     *
     * @param  string  $lineId  The id of its newest line.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function fault(string $lineId, array $fields = []): array
    {
        return self::item([
            'id' => 'GroupGroupGroupGroup01',
            'taskListKey' => 'systemFaults',
            'record' => ['type' => 'logEntry', 'id' => $lineId, 'etag' => '"r7027e88cd07ec97da4cb8061c42ea879"'],
            'person' => null,
            'staleBackup' => false,
            'title' => 'Could not reach the chat service: connection timed out after 30 s',
            'count' => 3,
            'lastSeenAt' => self::at('-1 hour'),
            ...$fields,
        ]);
    }

    /**
     * A security event of a limit counted by address, as readSecurityEvent answers it.
     *
     * @return array<string, mixed>
     */
    private static function securityEvent(): array
    {
        return [
            'id' => 'EventEventEventEvent01',
            'etag' => '"r5e016d2b1e04cc76999d6001786662e4"', 'type' => 'overLimit', 'rateLimitClass' => 'signIn', 'countedBy' => 'address', 'subject' => '192.0.2.10',
            'count' => 14, 'firstCountedAt' => self::at('-3 hours'), 'lastCountedAt' => self::at('-1 hour'),
        ];
    }
}
