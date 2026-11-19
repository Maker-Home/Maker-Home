<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The payments board and the work on a recovery case (docs/design.md PAY-26, PAY-35, ADM-12), with the
 * client faked: the board's columns, filters and row actions, the case's messages and notes, and adding a
 * note, logging a contact, sending a reminder, holding a case and releasing it.
 */
final class RecoveryCaseWorkTest extends AdminScreenTestCase
{
    /** Everything an admin who works cases holds. */
    private const array WORKS = ['money.recovery.list', 'money.recovery.view', 'money.recovery.work', 'members.person.view'];

    /** The standings of an open case, as the board asks for them by default. */
    private const string OPEN = 'retrying,waitingOnMember,withAdmins';

    /**
     * A case as an admin reads it, with what comes next, the last message, link and contact.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    private static function workedCase(string $word, array $fields = []): array
    {
        return B::recoveryCase($word, [
            'standing' => 'withAdmins',
            'nextStep' => ['type' => 'contact', 'on' => '2030-01-22'],
            'linkOpenedAt' => '2030-01-16T10:00:00Z',
            'lastMessageAt' => '2030-01-15T09:30:00Z',
            'lastContactAt' => null,
            'hold' => null,
            ...$fields,
        ]);
    }

    /**
     * A note on a case.
     *
     * @param  string  $word  Its id's word.
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    private static function note(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'words' => 'Left a message on their phone.',
            'contact' => false,
            'writtenAt' => A::MOMENT,
            'writtenBy' => A::personSummary('writer', 'Sample Treasurer'),
            ...$fields,
        ];
    }

    public function test_the_board_lists_open_cases_with_every_column_and_offers_each_open_row_a_contact_and_a_reminder(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-20T12:00:00Z'));
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases', 200, A::list([
            self::workedCase('case', ['lastContactAt' => '2030-01-17T15:00:00Z']),
            self::workedCase('held', ['hold' => ['reason' => 'Promised to pay', 'heldAt' => A::MOMENT, 'heldBy' => null, 'expectedPaymentOn' => '2030-01-25'], 'nextStep' => ['type' => 'expectedPayment', 'on' => '2030-01-25']]),
        ], 'nextCases'));

        $page = $this->get('/admin/recoveryCases');

        self::assertAdminPage($page);
        $page->assertDontSee('<span class="nav-link-title">Payments board</span>', false);
        $this->assertSame(['standing' => self::OPEN], $this->api->callsTo('GET', '/api/v1/recoveryCases')[0]['query']);
        $page->assertSeeInOrder(['Payer', 'For', 'Owed', 'Days overdue', 'Status', 'Last message', 'Link opened', 'Last contact', 'Next step']);
        $page->assertSeeInOrder(['Sample Payer', 'Sample Plan dues', '$50.00', '12', 'With admins', 'Contact the payer, 22 Jan 2030', 'Log a contact', 'Send a reminder']);
        $page->assertSeeInOrder(['On hold', 'Payment expected, 25 Jan 2030']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('payer').'"', false)
            ->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'" data-testid="caseLink"', false)
            ->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'/contact?return=board"', false)
            ->assertSee('href="http://localhost/admin/recoveryCases?cursor=nextCases"', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="sendReminder"'), 'A held case is offered no reminder.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="logContact"'));
    }

    public function test_the_board_says_nobody_is_behind(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases', 200, A::list([]));
        $this->get('/admin/recoveryCases')->assertSee('Nobody is behind.');
    }

    public function test_the_board_is_refused_in_the_apis_words_and_left_out_of_the_menu_for_a_person_who_may_not_list(): void
    {
        $this->signInHolding(['money.recovery.view']);
        $this->api->answer('GET', '/api/v1/recoveryCases', 403, A::refusal('permissionMissing', 'You may not see everyone who is behind.', permission: 'money.recovery.list'));
        $refused = $this->get('/admin/recoveryCases');
        $refused->assertStatus(403)->assertSee('You may not see everyone who is behind.');
        $refused->assertDontSee('<span class="nav-link-title">Payments board</span>', false);
    }

    public function test_the_boards_filters_are_sent_as_the_api_takes_them_and_values_it_does_not_take_are_dropped(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-03-10T12:00:00Z'));
        $this->signInHolding(self::WORKS);
        $this->api->fallback('GET', '/api/v1/recoveryCases', 200, A::list([]));

        $page = $this->get('/admin/recoveryCases?status=recovered&type=itemTerm&overdue=30&contacted=no&held=yes');
        $this->assertSame(['standing' => 'recovered', 'type' => 'itemTerm', 'until' => '2030-02-07', 'contacted' => 'false', 'held' => 'true'], $this->api->callsTo('GET', '/api/v1/recoveryCases')[0]['query']);
        $page->assertSee('No case is in this list.')->assertSee('4 on');

        $this->get('/admin/recoveryCases?status=everything&type=donation&overdue=-3&contacted=maybe');
        $this->assertSame(['standing' => self::OPEN], $this->api->callsTo('GET', '/api/v1/recoveryCases')[1]['query']);
    }

    public function test_a_person_who_may_only_list_is_drawn_each_act_on_the_board_disabled(): void
    {
        $this->signInHolding(['money.recovery.list']);
        $this->api->answer('GET', '/api/v1/recoveryCases', 200, A::list([self::workedCase('case')]));

        $page = $this->get('/admin/recoveryCases');

        $page->assertSee('Sample Plan dues')->assertDontSee('data-testid="caseLink"', false);
        self::assertControlDisabled($page, 'logContact');
        self::assertControlDisabled($page, 'sendReminder');
        $this->assertControlsDisabledNotLeftOut('/admin/recoveryCases', [PermissionKey::MoneyRecoveryList], function (): void {
            $this->api->answer('GET', '/api/v1/recoveryCases', 200, A::list([self::workedCase('case')]));
        }, ['caseLink']);
    }

    public function test_a_case_shows_its_messages_its_link_its_notes_as_plain_text_and_the_note_form(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-20T12:00:00Z'));
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['included' => [
            'messages' => A::list([['id' => A::id('message'), 'notificationKey' => 'payment.problem', 'channel' => 'email', 'sentAt' => A::MOMENT, 'state' => 'delivered', 'test' => false, 'blast' => null]], 'olderMessages'),
            'notes' => A::list([
                self::note('contact', ['words' => "Spoke on the phone.\n<b>Pays Friday</b>", 'contact' => true]),
                self::note('plain'),
            ]),
        ]]));

        $page = $this->get('/admin/recoveryCases/'.A::id('case'));

        self::assertAdminPage($page);
        $this->assertSame(['include' => 'messages,notes'], $this->api->callsTo('GET', '/api/v1/recoveryCases/'.A::id('case'))[0]['query']);
        $page->assertSeeInOrder(['Next step', 'Contact the payer, 22 Jan 2030']);
        $page->assertSeeInOrder(['Messages', 'When', 'Channel', 'Message', 'Status', 'Email', 'Payment problem', 'Delivered', 'Link opened']);
        $page->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'?messagesCursor=olderMessages"', false);
        $page->assertSeeInOrder(['Notes', 'Sample Treasurer', 'Contact', 'Spoke on the phone.', 'Sample Treasurer', 'Left a message on their phone.']);
        $page->assertSee('Spoke on the phone.<br>', false)->assertSee('&lt;b&gt;Pays Friday&lt;/b&gt;', false)->assertDontSee('<b>Pays Friday</b>', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="noteContact"'));
        $page->assertSee('data-testid="noteForm"', false)->assertSee('I contacted the payer')->assertSee('Add note')
            ->assertSee('data-testid="logContact"', false)->assertSee('data-testid="sendReminder"', false)->assertSee('data-testid="holdCase"', false);
    }

    public function test_a_held_case_shows_its_hold_and_offers_release_and_no_reminder(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', [
            'held' => true, 'linkOpenedAt' => null,
            'hold' => ['reason' => 'Promised to pay on payday.', 'heldAt' => A::MOMENT, 'heldBy' => A::personSummary('writer', 'Sample Treasurer'), 'expectedPaymentOn' => '2030-01-25'],
            'included' => ['messages' => A::list([]), 'notes' => A::list([])],
        ]));

        $page = $this->get('/admin/recoveryCases/'.A::id('case'));

        $page->assertSeeInOrder(['Hold', 'Promised to pay on payday.', 'Payment expected 25 Jan 2030.', 'Held', 'by Sample Treasurer']);
        $page->assertSee('No message was sent.')->assertSee('Link not opened')->assertSee('No note was written.');
        $page->assertSee('data-testid="releaseHold"', false)->assertDontSee('data-testid="sendReminder"', false)->assertDontSee('data-testid="holdCase"', false);
    }

    public function test_a_later_page_of_notes_is_read_by_its_list(): void
    {
        $this->signInHolding(self::WORKS);
        $notesPath = '/api/v1/recoveryCases/'.A::id('case').'/notes';
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['included' => ['messages' => A::list([]), 'notes' => A::list([self::note('newest')], 'older')]]));
        $this->api->answer('GET', $notesPath, 200, A::list([self::note('oldest', ['words' => 'The first note.'])]));

        $this->get('/admin/recoveryCases/'.A::id('case').'?notesCursor=older')->assertSee('The first note.')->assertDontSee('Left a message on their phone.');
        $this->assertSame(['cursor' => 'older'], $this->api->callsTo('GET', $notesPath)[0]['query']);
    }

    public function test_a_caller_given_no_includes_sees_no_messages_or_notes_and_each_act_disabled(): void
    {
        $this->signInHolding(['money.recovery.view']);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, B::recoveryCase('case'));
        $page = $this->get('/admin/recoveryCases/'.A::id('case'))->assertDontSee('data-testid="caseMessages"', false)->assertDontSee('data-testid="caseNotes"', false);
        foreach (['logContact', 'sendReminder', 'holdCase', 'closeCase'] as $control) {
            self::assertControlDisabled($page, $control);
        }
        $this->assertControlsDisabledNotLeftOut('/admin/recoveryCases/'.A::id('case'), [PermissionKey::MoneyRecoveryView], function (): void {
            $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['included' => ['messages' => A::list([]), 'notes' => A::list([])]]));
        });
    }

    public function test_a_note_is_added_with_its_key_a_contact_when_ticked_and_an_empty_note_sends_nothing(): void
    {
        $this->signInHolding(self::WORKS);
        $path = '/api/v1/recoveryCases/'.A::id('case').'/notes';
        $casePage = '/admin/recoveryCases/'.A::id('case');
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['included' => ['messages' => A::list([]), 'notes' => A::list([])]]));
        $this->api->answer('POST', $path, 201, self::note('new', ['contact' => true]));
        $this->api->answer('POST', $path, 201, self::note('plain'));

        $this->assertBackWithRefusal($this->post($casePage.'/notes', ['form' => 'addNote', 'words' => ' ', 'idempotencyKey' => str_repeat('n', 32)]),
            'http://localhost'.$casePage, 'Nothing was sent. Correct the fields marked.', 'addNote-words');
        $this->assertCount(0, $this->api->callsTo('POST', $path));

        $this->post($casePage.'/notes', ['form' => 'addNote', 'words' => 'Called them.', 'contact' => '1', 'idempotencyKey' => str_repeat('n', 32)])
            ->assertRedirect('http://localhost'.$casePage);
        $sent = $this->api->callsTo('POST', $path)[0];
        $this->assertSame(['words' => 'Called them.', 'contact' => true], $sent['body']);
        $this->assertSame(str_repeat('n', 32), $sent['headers']['Idempotency-Key']);
        $this->assertSame('The contact is logged.', session('admin.done'));

        $this->post($casePage.'/notes', ['form' => 'addNote', 'words' => 'Waiting on them.', 'idempotencyKey' => str_repeat('o', 32)]);
        $this->assertSame(['words' => 'Waiting on them.', 'contact' => false], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('The note is added.', session('admin.done'));
    }

    public function test_a_contact_logged_from_the_board_always_records_a_contact_and_goes_back_to_the_board(): void
    {
        $this->signInHolding(self::WORKS);
        $path = '/api/v1/recoveryCases/'.A::id('case').'/notes';
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case'));
        $this->api->answer('POST', $path, 201, self::note('new', ['contact' => true]));
        $this->api->answer('POST', $path, 404, A::refusal('notFound', 'There is no such case.'));

        $form = $this->get('/admin/recoveryCases/'.A::id('case').'/contact?return=board');
        self::assertAdminPage($form);
        $form->assertSee('Log a contact with Sample Payer')->assertSee('Log the contact')->assertSee('name="return" value="board"', false)
            ->assertSee('href="http://localhost/admin/recoveryCases"', false);

        $this->post('/admin/recoveryCases/'.A::id('case').'/notes', ['form' => 'logContact', 'return' => 'board', 'words' => 'Texted them.', 'idempotencyKey' => str_repeat('c', 32)])
            ->assertRedirect('http://localhost/admin/recoveryCases');
        $this->assertSame(['words' => 'Texted them.', 'contact' => true], $this->api->callsTo('POST', $path)[0]['body']);

        $this->assertBackWithRefusal($this->post('/admin/recoveryCases/'.A::id('case').'/notes', ['form' => 'logContact', 'return' => 'board', 'words' => 'Again.', 'idempotencyKey' => str_repeat('d', 32)]),
            'http://localhost/admin/recoveryCases/'.A::id('case').'/contact?return=board', 'There is no such case.');
    }

    public function test_a_return_that_is_not_the_board_goes_back_to_the_case(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('POST', '/api/v1/recoveryCases/'.A::id('case').'/notes', 201, self::note('new', ['contact' => true]));

        $this->post('/admin/recoveryCases/'.A::id('case').'/notes', ['form' => 'logContact', 'return' => 'https://elsewhere.example', 'words' => 'Texted them.', 'idempotencyKey' => str_repeat('c', 32)])
            ->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
    }

    public function test_a_reminder_is_sent_with_its_key_and_a_refusal_is_shown_where_it_was_pressed(): void
    {
        $this->signInHolding(self::WORKS);
        $path = '/api/v1/recoveryCases/'.A::id('case').'/reminders';
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['included' => ['messages' => A::list([]), 'notes' => A::list([])]]));
        $this->api->fallback('GET', '/api/v1/recoveryCases', 200, A::list([self::workedCase('case')]));
        $this->api->answer('POST', $path, 202, self::workedCase('case'));
        $this->api->answer('POST', $path, 409, A::refusal('caseNotOpen', 'This case is on hold. Release it first.'));
        $this->api->answer('POST', $path, 409, A::refusal('caseNotOpen', 'This case is recovered.'));

        $this->post('/admin/recoveryCases/'.A::id('case').'/reminders', ['idempotencyKey' => str_repeat('r', 32)])
            ->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $this->assertSame(str_repeat('r', 32), $this->api->callsTo('POST', $path)[0]['headers']['Idempotency-Key']);
        $this->assertSame('A reminder is on its way to Sample Payer, with a new link.', session('admin.done'));

        $this->assertBackWithRefusal($this->post('/admin/recoveryCases/'.A::id('case').'/reminders', ['idempotencyKey' => str_repeat('s', 32)]),
            'http://localhost/admin/recoveryCases/'.A::id('case'), 'This case is on hold. Release it first.');
        $this->assertBackWithRefusal($this->post('/admin/recoveryCases/'.A::id('case').'/reminders', ['idempotencyKey' => str_repeat('t', 32), 'return' => 'board']),
            'http://localhost/admin/recoveryCases', 'This case is recovered.');
    }

    public function test_a_case_is_held_with_its_reason_and_day_and_a_form_that_cannot_be_sent_sends_nothing(): void
    {
        $this->signInHolding(self::WORKS);
        $path = '/api/v1/recoveryCases/'.A::id('case').'/hold';
        $formPage = 'http://localhost/admin/recoveryCases/'.A::id('case').'/hold';
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case'));
        $this->api->answer('PUT', $path, 200, self::workedCase('case'));
        $this->api->answer('PUT', $path, 200, self::workedCase('case'));
        $this->api->answer('PUT', $path, 409, A::refusal('caseNotOpen', 'This case is recovered, so it is not held.'));

        $form = $this->get('/admin/recoveryCases/'.A::id('case').'/hold');
        self::assertAdminPage($form);
        $form->assertSee('Hold the case of Sample Payer')->assertSee('Expected payment date')->assertSee('name="_method" value="PUT"', false);

        $this->assertBackWithRefusal($this->put('/admin/recoveryCases/'.A::id('case').'/hold', ['reason' => '', 'expectedPaymentOn' => 'soon']),
            $formPage, 'Nothing was sent. Correct the fields marked.', 'holdCase-expectedPaymentOn');
        $this->assertCount(0, $this->api->callsTo('PUT', $path));

        $this->put('/admin/recoveryCases/'.A::id('case').'/hold', ['reason' => 'Promised to pay.', 'expectedPaymentOn' => '2030-01-25'])
            ->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $this->assertSame(['reason' => 'Promised to pay.', 'expectedPaymentOn' => '2030-01-25'], $this->api->callsTo('PUT', $path)[0]['body']);
        $this->assertSame('The case is on hold until 25 Jan 2030. No message or retry follows until then.', session('admin.done'));

        $this->put('/admin/recoveryCases/'.A::id('case').'/hold', ['reason' => 'Lost their job.', 'expectedPaymentOn' => '']);
        $this->assertSame(['reason' => 'Lost their job.'], $this->api->callsTo('PUT', $path)[1]['body']);
        $this->assertSame('The case is on hold. No message or retry follows until it is released.', session('admin.done'));

        $this->assertBackWithRefusal($this->put('/admin/recoveryCases/'.A::id('case').'/hold', ['reason' => 'Late.']), $formPage, 'This case is recovered, so it is not held.');
    }

    public function test_a_hold_is_released_and_a_refusal_is_shown_on_the_case(): void
    {
        $this->signInHolding(self::WORKS);
        $path = '/api/v1/recoveryCases/'.A::id('case').'/hold';
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['included' => ['messages' => A::list([]), 'notes' => A::list([])]]));
        $this->api->answer('DELETE', $path, 200, self::workedCase('case'));
        $this->api->answer('DELETE', $path, 409, A::refusal('caseNotOpen', 'This case is ended, so it has no hold to release.'));

        $this->delete('/admin/recoveryCases/'.A::id('case').'/hold')->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $this->assertCount(1, $this->api->callsTo('DELETE', $path));
        $this->assertSame('The hold is released. The messages start again from the first.', session('admin.done'));

        $this->assertBackWithRefusal($this->delete('/admin/recoveryCases/'.A::id('case').'/hold'),
            'http://localhost/admin/recoveryCases/'.A::id('case'), 'This case is ended, so it has no hold to release.');
    }
}
