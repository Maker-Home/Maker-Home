<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\Recovery\RecoveryCaseList;
use App\Support\Admin\Lists\BuiltInView;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\OperationPermission;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The payments board and the work on a recovery case (docs/design.md PAY-26, PAY-35, ADM-12, ADM-1), with
 * the client faked: the board's columns and row actions, its list's bar (the declaration, every filter
 * shown from the start, each left out without the permission that shows it, the built-in views, the bare
 * address listing every case, each way in opening the Open view, a mended address and a refusal above the
 * rows), the case's messages and notes, and adding a
 * note, logging a contact, sending a reminder, holding a case and releasing it.
 */
final class RecoveryCaseWorkTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** Everything an admin who works cases holds. */
    private const array WORKS = ['money.recoveryCase.view', 'money.recoveryCase.view', 'money.graceExtension.delete', 'money.graceExtension.edit', 'money.recoveryCase.close', 'money.recoveryCase.edit', 'money.recoveryCase.hold', 'money.recoveryCase.release', 'money.recoveryCase.edit', 'members.person.view', 'members.personPhoto.view', 'money.account.view'];

    /** The standings of an open case, as the board's Open view asks for them. */
    private const string OPEN = 'retrying,waitingOnMember,withAdmins';

    /** The board's address. */
    private const string BOARD = 'http://localhost/admin/recoveryCases';

    /** The address of the board's Open view, where each way in leads. */
    private const string OPEN_VIEW = self::BOARD.'?standing=retrying%2CwaitingOnMember%2CwithAdmins&view=built-in-open';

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
            'etag' => '"r7d77bbebc33d2ad3825caff18ab96386"',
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

        $page = $this->get(self::OPEN_VIEW);

        self::assertAdminPage($page);
        $page->assertDontSee('<span class="nav-link-title">Payments board</span>', false);
        $this->assertSame(['standing' => self::OPEN, 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/recoveryCases')[0]['query']);
        $page->assertSee('<summary class="btn mh-btn--soft">View: Open<', false)->assertSee('>Status: Open<', false);
        $page->assertSeeInOrder(['Payer', 'For', 'Owed', 'Days overdue', 'Status', 'Last message', 'Link opened', 'Last contact', 'Next step']);
        $page->assertSeeInOrder(['Sample Payer', 'Sample Plan dues', '$50.00', '12', 'With admins', 'Contact the payer, 22 Jan 2030', 'Log a contact', 'Send a reminder']);
        $page->assertSeeInOrder(['On hold', 'Payment expected, 25 Jan 2030']);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('payer').'"', false)
            ->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'?from=%2Fadmin%2FrecoveryCases%3Fstanding%3Dretrying%252CwaitingOnMember%252CwithAdmins%26view%3Dbuilt-in-open" data-testid="caseLink"', false)
            ->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'/contact?return=board"', false)
            ->assertSee('href="http://localhost/admin/recoveryCases?standing=retrying%2CwaitingOnMember%2CwithAdmins&amp;cursor=nextCases"', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="sendReminder"'), 'A held case is offered no reminder.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-testid="logContact"'));
    }

    public function test_the_board_says_nobody_is_behind(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->fallback('GET', '/api/v1/recoveryCases', 200, A::list([]));
        $this->get('/admin/recoveryCases')->assertSee('Nobody is behind.');
        $this->get(self::OPEN_VIEW)->assertSee('Nobody is behind.');
        $this->get('/admin/recoveryCases?standing=recovered')->assertSee('No case is in this list.');
    }

    public function test_the_board_is_refused_in_the_apis_words_and_left_out_of_the_menu_for_a_person_who_may_not_list(): void
    {
        $this->signInHolding(['money.recoveryCase.view']);
        $this->api->answer('GET', '/api/v1/recoveryCases', 403, A::refusal('permissionMissing', 'You may not see everyone who is behind.', permission: 'money.recoveryCase.view'));
        $refused = $this->get('/admin/recoveryCases');
        $refused->assertStatus(403)->assertSee('You may not see everyone who is behind.');
        $refused->assertDontSee('<span class="nav-link-title">Payments board</span>', false);
    }

    public function test_the_board_declares_every_filter_from_the_start_with_the_permission_that_shows_it_and_a_view_for_each_status(): void
    {
        $list = app(ListRegistry::class)->named(RecoveryCaseList::ROUTE, RecoveryCaseList::OPERATION);

        $this->assertEquals(RecoveryCaseList::declaration(), $list);
        $this->assertSame(['listRecoveryCases', RecoveryCaseList::class, null, null, []], [$list->operation, $list->neighbors, $list->report, $list->search, $list->orders]);
        $this->assertSame([
            ['standing', 'Status', true, ['money.account.view']], ['type', 'Type', true, ['money.account.view']], ['from', 'First due', true, ['money.account.view']],
            ['contacted', 'Contact logged', true, ['members.person.view']], ['held', 'On hold', true, ['money.account.view']],
        ], array_map(static fn (ListFilter $filter): array => [$filter->field, $filter->label, $filter->shown, array_map(static fn (PermissionKey|string $key): string => $key instanceof PermissionKey ? $key->value : OperationPermission::of($key), $filter->shownWith)], $list->filters));
        $this->assertSame([self::OPEN => 'Open', 'withAdmins' => 'With admins', 'waitingOnMember' => 'Waiting on member', 'retrying' => 'Retrying', 'recovered' => 'Recovered', 'ended' => 'Ended'], $list->filters[0]->choices);
        $this->assertSame(['membershipTerm' => 'Membership dues', 'itemTerm' => 'Recurring item'], $list->filters[1]->choices);
        $this->assertTrue($list->filters[2]->lastDayIncluded);
        $this->assertSame(
            ['Open' => ['standing' => self::OPEN], 'With admins' => ['standing' => 'withAdmins'], 'Waiting on member' => ['standing' => 'waitingOnMember'], 'Retrying' => ['standing' => 'retrying'], 'Recovered' => ['standing' => 'recovered'], 'Ended' => ['standing' => 'ended']],
            array_combine(array_map(static fn (BuiltInView $view): string => $view->name, $list->views), array_map(static fn (BuiltInView $view): array => $view->query, $list->views)),
        );
        $this->assertSame(self::OPEN_VIEW, app(RecoveryCaseList::class)->openAddress());
    }

    public function test_the_bare_address_lists_every_case_with_every_filter_shown_not_set(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases', 200, A::list([]));

        $html = (string) $this->get('/admin/recoveryCases')->assertOk()->getContent();

        $this->assertSame([['returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/recoveryCases'), 'query'), 'Nothing narrows the list that its address does not say.');
        $form = self::between($html, '<form method="get" action="'.self::BOARD.'"', '</form>');
        $at = 0;
        foreach (['standing' => 'Status', 'type' => 'Type', 'from' => 'First due', 'contacted' => 'Contact logged', 'held' => 'On hold'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
            $this->assertGreaterThan($at, strpos($form, 'pill-'.$field));
            $at = (int) strpos($form, 'pill-'.$field);
        }
        $this->assertMatchesRegularExpression('#name="standing" value="'.self::OPEN.'"\s*>\s*<span>Open</span>#', $form);
        $this->assertStringContainsString('<label class="form-label" for="bar-until">To</label>', $form);
        foreach (['data-testid="statusChips"', 'data-testid="caseFilters"', 'Overdue more than', 'data-testid="clearAll"'] as $none) {
            $this->assertStringNotContainsString($none, $html, 'None of the old chips and filters, and nothing to clear.');
        }
        $this->assertStringContainsString('<script src="/assets/listBar.js?v=', $html);
    }

    public function test_the_boards_filters_are_sent_as_the_api_takes_them_and_drawn_as_pills(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-15T12:00:00Z'));
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases', 200, A::list([], 'nextCases'));

        $html = (string) $this->get('/admin/recoveryCases?standing=recovered&type=itemTerm&until=2030-02-07&contacted=no&held=yes')->assertOk()->getContent();

        $this->assertSame(['standing' => 'recovered', 'type' => 'itemTerm', 'until' => '2030-02-07', 'contacted' => 'false', 'held' => 'true', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/recoveryCases')[0]['query']);
        foreach (['Status: Recovered', 'Type: Recurring item', 'First due: until Feb 7', 'Contact logged: No', 'On hold: Yes'] as $pill) {
            $this->assertStringContainsString('>'.$pill.'<', $html);
        }
        $this->assertStringContainsString('No case is in this list.', $html);
        $this->assertStringContainsString('href="'.self::BOARD.'?standing=recovered&amp;type=itemTerm&amp;until=2030-02-07&amp;contacted=no&amp;held=yes&amp;cursor=nextCases"', $html, 'The next page keeps the filters.');
        $this->assertStringContainsString('href="'.self::BOARD.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html);
    }

    public function test_each_built_in_view_is_a_link_and_the_button_names_the_view_open(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->fallback('GET', '/api/v1/recoveryCases', 200, A::list([]));

        $plain = (string) $this->get('/admin/recoveryCases')->assertOk()->getContent();
        $waiting = (string) $this->get('/admin/recoveryCases?standing=waitingOnMember')->assertOk()->getContent();

        $views = self::between($plain, 'data-testid="views"', '</details>');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $views);
        $at = 0;
        foreach (['?standing=retrying%2CwaitingOnMember%2CwithAdmins&amp;view=built-in-open" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Open', '?standing=withAdmins&amp;view=built-in-with-admins" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">With admins', '?standing=waitingOnMember&amp;view=built-in-waiting-on-member" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Waiting on member', '?standing=retrying&amp;view=built-in-retrying" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Retrying', '?standing=recovered&amp;view=built-in-recovered" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Recovered', '?standing=ended&amp;view=built-in-ended" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Ended'] as $view) {
            $here = strpos($views, '<a class="dropdown-item" href="'.self::BOARD.$view.'<span class="mh-bar__builtIn" title="Built-in view.');
            $this->assertNotFalse($here, $view);
            $this->assertGreaterThan($at, $here, 'In the order declared.');
            $at = $here;
        }
        foreach (['dropdown-divider', 'saveAsNewView', 'Export'] as $none) {
            $this->assertStringNotContainsString($none, $plain, 'The board has no saved views and no Export.');
        }
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Waiting on member<', $waiting);
    }

    public function test_filters_and_views_are_drawn_disabled_for_a_person_not_shown_their_fields(): void
    {
        $this->signInHolding(['money.recoveryCase.view', 'members.person.view', 'members.personPhoto.view']);
        $this->api->fallback('GET', '/api/v1/recoveryCases', 200, A::list([]));

        $html = (string) $this->get('/admin/recoveryCases')->assertOk()->getContent();
        $this->get(self::OPEN_VIEW)->assertStatus(303)->assertRedirect(self::BOARD);

        $this->assertStringContainsString('data-testid="pill-contacted"', $html);
        foreach (['standing', 'type', 'from', 'held'] as $field) {
            $this->assertMatchesRegularExpression('#disabled title="'.NoPermission::WORDS.'" data-testid="(pill|more)-'.$field.'"#', $html, 'Each field the person is not shown is drawn disabled: '.$field);
        }
        $this->assertStringContainsString('data-testid="builtInViewDisabled"', $html);
        $this->assertSame([['returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/recoveryCases'), 'query'));
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding(self::WORKS);

        $this->get('/admin/recoveryCases?status=recovered&overdue=30&type=donation&contacted=maybe&held=')->assertStatus(303)->assertRedirect(self::BOARD);
        $this->get('/admin/recoveryCases?standing=ended&cursor=')->assertStatus(303)->assertRedirect(self::BOARD.'?standing=ended');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/recoveryCases'));
    }

    public function test_a_refusal_of_the_board_is_shown_above_the_rows_under_the_bar(): void
    {
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases', 400, A::refusal('malformed', 'The last day is on or after the first.'));

        $page = $this->get('/admin/recoveryCases?from=2030-02-01&until=2030-01-01');

        self::assertAdminPage($page, 400);
        $html = (string) $page->getContent();
        $this->assertLessThan(strpos($html, 'The last day is on or after the first.'), strpos($html, 'data-testid="listBar"'));
        $this->assertLessThan(strpos($html, 'The last day is on or after the first.'), strpos($html, 'data-testid="recoveryCases"'));
        $page->assertDontSee('data-testid="noCases"', false)->assertDontSee('data-testid="caseRow"', false);
    }

    public function test_a_person_who_may_only_list_is_drawn_each_act_on_the_board_disabled(): void
    {
        $this->signInHolding(['money.recoveryCase.view']);
        $this->api->answer('GET', '/api/v1/recoveryCases', 200, A::list([self::workedCase('case')]));

        $page = $this->get('/admin/recoveryCases');

        $page->assertSee('Sample Plan dues')->assertSee('data-testid="caseLink"', false);
        self::assertControlDisabled($page, 'logContact');
        self::assertControlDisabled($page, 'sendReminder');
        $this->assertControlsDisabledNotLeftOut('/admin/recoveryCases', [PermissionKey::MoneyRecoveryCaseView], function (): void {
            $this->api->answer('GET', '/api/v1/recoveryCases', 200, A::list([self::workedCase('case')]));
        }, ['caseLink', 'listForm', 'apply']);
    }

    public function test_a_case_shows_its_messages_its_link_its_notes_as_plain_text_and_add_note(): void
    {
        $this->travelTo(new \DateTimeImmutable('2030-01-20T12:00:00Z'));
        $this->signInHolding(self::WORKS);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['included' => [
            'messages' => A::list([['id' => A::id('message'), 'etag' => '"r357401682fbb5ff88dd5dcd9c00cf19c"', 'person' => ['id' => 'PersonPersonPersonPe01', 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'eventRegistrationId' => null, 'notificationKey' => 'payment.problem', 'channel' => 'email', 'sentAt' => A::MOMENT, 'state' => 'delivered', 'test' => false, 'broadcast' => null]], 'olderMessages'),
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
        $page->assertSee('href="http://localhost/admin/recoveryCases/'.A::id('case').'/note" data-mh-modal', false)->assertSee('Add note')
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
        $this->assertSame(['cursor' => 'older', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', $notesPath)[0]['query']);
    }

    public function test_a_caller_given_no_includes_sees_no_messages_or_notes_and_each_act_disabled(): void
    {
        $this->signInHolding(['money.recoveryCase.view']);
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, B::recoveryCase('case'));
        $page = $this->get('/admin/recoveryCases/'.A::id('case'))->assertDontSee('data-testid="caseMessages"', false)->assertDontSee('data-testid="caseNotes"', false);
        foreach (['logContact', 'sendReminder', 'holdCase', 'closeCase'] as $control) {
            self::assertControlDisabled($page, $control);
        }
        $this->assertControlsDisabledNotLeftOut('/admin/recoveryCases/'.A::id('case'), [PermissionKey::MoneyRecoveryCaseView], function (): void {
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
            'http://localhost'.$casePage.'/note', 'Nothing was sent. Correct the fields marked.', 'addNote-words');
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
            ->assertSee('href="'.e(self::OPEN_VIEW).'"', false);

        $this->post('/admin/recoveryCases/'.A::id('case').'/notes', ['form' => 'logContact', 'return' => 'board', 'words' => 'Texted them.', 'idempotencyKey' => str_repeat('c', 32)])
            ->assertRedirect(self::OPEN_VIEW);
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
        $path = '/api/v1/recoveryCases/'.A::id('case').'/sendReminder';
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
            self::OPEN_VIEW, 'This case is recovered.');
    }

    public function test_hold_goes_with_the_tag_its_form_was_drawn_with_and_a_change_since_is_drawn_in_place_from_the_case_as_it_stands(): void
    {
        $this->signInHolding(self::WORKS);
        $drawn = '"r133e6d80b3de0ec06c8a382d938baa87"';
        $formPage = 'http://localhost/admin/recoveryCases/'.A::id('case').'/hold';
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case'));
        $this->api->answer('POST', '/api/v1/recoveryCases/'.A::id('case').'/hold', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['etag' => '"r0000000000000000000000000000beef"', 'payer' => A::personSummary('payer', 'Sample Renamed')]));

        $this->get($formPage)->assertOk()->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
        $this->call('PUT', $formPage, ['etag' => $drawn, 'reason' => 'Promised to pay.', 'expectedPaymentOn' => ''], [], [], InPlace::fromModal('http://localhost/admin/recoveryCases/'.A::id('case')))->assertRedirect($formPage);

        $this->assertSame($drawn, $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/hold')[0]['headers']['If-Match'] ?? null);
        $form = $this->get($formPage)->assertOk();
        $form->assertSeeInOrder(['Hold the case of Sample Renamed', 'data-testid="refusal"', 'Someone changed this since you opened it. Open it again and make your change there.'], false);
        $form->assertSee('Promised to pay.')->assertSee('<input type="hidden" name="etag" value="'.e($drawn).'">', false);
    }

    public function test_a_case_is_held_with_its_reason_and_day_and_a_form_that_cannot_be_sent_sends_nothing(): void
    {
        $this->signInHolding(self::WORKS);
        $path = '/api/v1/recoveryCases/'.A::id('case').'/hold';
        $formPage = 'http://localhost/admin/recoveryCases/'.A::id('case').'/hold';
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case'));
        $this->api->answer('POST', $path, 200, self::workedCase('case'));
        $this->api->answer('POST', $path, 200, self::workedCase('case'));
        $this->api->answer('POST', $path, 409, A::refusal('caseNotOpen', 'This case is recovered, so it is not held.'));

        $form = $this->get('/admin/recoveryCases/'.A::id('case').'/hold');
        self::assertAdminPage($form);
        $form->assertSee('Hold the case of Sample Payer')->assertSee('Expected payment date')->assertSee('name="_method" value="PUT"', false);

        $this->assertBackWithRefusal($this->put('/admin/recoveryCases/'.A::id('case').'/hold', ['etag' => self::TAG, 'reason' => '', 'expectedPaymentOn' => 'soon']),
            $formPage, 'Nothing was sent. Correct the fields marked.', 'holdCase-expectedPaymentOn');
        $this->assertCount(0, $this->api->callsTo('POST', $path));

        $this->put('/admin/recoveryCases/'.A::id('case').'/hold', ['etag' => self::TAG, 'reason' => 'Promised to pay.', 'expectedPaymentOn' => '2030-01-25'])
            ->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $this->assertSame(['reason' => 'Promised to pay.', 'expectedPaymentOn' => '2030-01-25'], $this->api->callsTo('POST', $path)[0]['body']);
        $this->assertSame('The case is on hold until 25 Jan 2030. No message or retry follows until then.', session('admin.done'));

        $this->put('/admin/recoveryCases/'.A::id('case').'/hold', ['etag' => self::TAG, 'reason' => 'Lost their job.', 'expectedPaymentOn' => '']);
        $this->assertSame(['reason' => 'Lost their job.'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('The case is on hold. No message or retry follows until it is released.', session('admin.done'));

        $this->assertBackWithRefusal($this->put('/admin/recoveryCases/'.A::id('case').'/hold', ['etag' => self::TAG, 'reason' => 'Late.']), $formPage, 'This case is recovered, so it is not held.');
    }

    public function test_a_hold_is_released_and_a_refusal_is_shown_on_the_case(): void
    {
        $this->signInHolding(self::WORKS);
        $path = '/api/v1/recoveryCases/'.A::id('case').'/release';
        $this->api->fallback('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase('case', ['included' => ['messages' => A::list([]), 'notes' => A::list([])]]));
        $this->api->answer('POST', $path, 200, self::workedCase('case'));
        $this->api->answer('POST', $path, 409, A::refusal('caseNotOpen', 'This case is ended, so it has no hold to release.'));

        $this->delete('/admin/recoveryCases/'.A::id('case').'/hold', ['etag' => self::TAG])->assertRedirect('http://localhost/admin/recoveryCases/'.A::id('case'));
        $this->assertCount(1, $this->api->callsTo('POST', $path));
        $this->assertSame('The hold is released. The messages start again from the first.', session('admin.done'));

        $this->assertBackWithRefusal($this->delete('/admin/recoveryCases/'.A::id('case').'/hold', ['etag' => self::TAG]),
            'http://localhost/admin/recoveryCases/'.A::id('case'), 'This case is ended, so it has no hold to release.');
    }

    /**
     * The part of a page from one text to the next text after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
