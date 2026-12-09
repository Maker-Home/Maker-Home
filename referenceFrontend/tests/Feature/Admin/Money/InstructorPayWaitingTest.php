<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The treasurer's page of instructor pay and its Waiting tab (docs/design.md INS-4, INS-5), with the
 * client faked: the menu entry, offered and drawn disabled; the lines that wait grouped under each class,
 * with each column's words for a pay line and a correction; Approve, which removes its row; Change
 * amount's form, its save, after which the instructor's rows of the class leave the tab, and a refusal
 * drawn in it; both buttons disabled with their words for a person who may not manage instructor pay;
 * the empty tab; and the task leading to its row.
 */
final class InstructorPayWaitingTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** The treasurer's permissions for instructor pay. */
    private const array TREASURER = ['money.instructorEarning.view', 'money.instructorPayment.view', 'money.instructorEarning.approve', 'money.instructorEarning.correct', 'money.instructorPayment.create', 'money.instructorPayment.void'];

    /** The list's path on the API. */
    private const string LIST = '/api/v1/instructorEarnings';

    /**
     * Every page of the tabs reads the reimbursement requests beside the lines: none, unless a test says so.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/reimbursementRequests', 200, A::list([]));
    }

    /**
     * A line as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, mixed>  $fields  Fields that differ from a pay line of a flat fee.
     * @return array<string, mixed>
     */
    private static function line(string $word, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"rad6e01b67aa0eccd5893014cb4193e35"',
            'instructor' => ['id' => A::id('instructor'), 'etag' => '"ra77ab3bfea17814815f195d91e9af8d8"', 'name' => 'Sample Instructor'],
            'event' => ['id' => A::id('laser'), 'etag' => '"rd402aad571ef3e60a296fba34d4466ee"', 'name' => 'Laser engraver basics'],
            'reimbursementRequest' => null,
            'type' => 'pay',
            'amount' => ['amount' => 5000, 'currency' => 'USD'],
            'corrects' => null,
            'reason' => null,
            'facts' => self::facts(['type' => 'flat', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'per' => 'class']),
            'status' => 'waiting',
            'payment' => null,
            ...$fields,
        ];
    }

    /**
     * What a line was worked from.
     *
     * @param  array<string, mixed>  $terms  The arrangement's type and what it needs.
     * @param  array<string, mixed>  $fields  Facts that differ.
     * @return array<string, mixed>
     */
    private static function facts(array $terms, array $fields = []): array
    {
        return [
            'terms' => ['type' => null, 'amount' => null, 'per' => null, 'hours' => null, 'percent' => null, 'materialsFeeCounts' => null, ...$terms],
            'meetings' => 1,
            'scheduledSeconds' => 10800,
            'taughtSeconds' => 9000,
            'headCount' => 12,
            'feesCollected' => ['amount' => 48000, 'currency' => 'USD'],
            'percent' => 100,
            ...$fields,
        ];
    }

    public function test_the_menu_offers_instructor_pay_after_the_disputes(): void
    {
        $this->signInHolding([...self::TREASURER, 'money.dispute.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([]));

        $page = $this->get('/admin/instructorPay');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Instructor pay');
        self::assertMenuEntryIn($page, 'Instructor pay', 'Financials');
        $page->assertSeeInOrder(['>Disputes<', '>Instructor pay<'], false);
        $this->assertSame(['status' => 'waiting', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
    }

    public function test_the_menu_draws_instructor_pay_disabled_without_the_permission(): void
    {
        $this->signInHolding(['money.dispute.view']);
        $this->api->answer('GET', '/api/v1/disputes', 200, A::list([]));

        self::assertMenuDisables($this->get('/admin/disputes'), 'Instructor pay');
    }

    public function test_the_waiting_tab_groups_the_lines_under_each_class_with_the_words_of_each_column(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([
            self::line('pay'),
            self::line('hourly', ['event' => ['id' => A::id('weld'), 'etag' => '"r94f141e901e01b67e31306921c4533a3"', 'name' => 'Welding one'], 'amount' => ['amount' => 6250, 'currency' => 'USD'],
                'facts' => self::facts(['type' => 'hourly', 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'hours' => 'taught'])]),
            self::line('share', ['instructor' => ['id' => A::id('second'), 'etag' => '"r41dc8b2d3b7709735c39962e0d3462cf"', 'name' => 'Second Instructor'], 'amount' => ['amount' => 24000, 'currency' => 'USD'],
                'facts' => self::facts(['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false], ['percent' => 50])]),
            self::line('fix', ['type' => 'correction', 'corrects' => A::id('pay'), 'reason' => 'A seat was refunded.', 'amount' => ['amount' => -1500, 'currency' => 'USD'], 'facts' => null]),
            self::line('older', ['type' => 'correction', 'corrects' => A::id('approved'), 'reason' => 'The second meeting was cut short.', 'event' => ['id' => A::id('weld'), 'etag' => '"r94f141e901e01b67e31306921c4533a3"', 'name' => 'Welding one'], 'amount' => ['amount' => -500, 'currency' => 'USD']]),
        ], 'nextWaiting'));
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('approved', ['event' => ['id' => A::id('weld'), 'etag' => '"r94f141e901e01b67e31306921c4533a3"', 'name' => 'Welding one'], 'amount' => ['amount' => 7500, 'currency' => 'USD'], 'status' => 'approved'])]));

        $page = $this->get('/admin/instructorPay');

        self::assertAdminPage($page);
        $page->assertSee('<h1', false)->assertSee('Instructor pay')->assertSee('aria-current="page"', false);
        $page->assertSeeInOrder([
            'Laser engraver basics', 'Instructor', 'Worked from', 'Amount', 'Type',
            'Sample Instructor', 'Flat fee: $50.00 for the class', '$50.00', 'Pay',
            'Second Instructor', 'Percent of fees: 100%, $480.00 in fees, 50% share', '$240.00', 'Pay',
            'Sample Instructor', 'A seat was refunded.', '-$15.00', 'Correction of the pay of $50.00',
            'Welding one',
            'Sample Instructor', 'Hourly: $25.00 an hour, for the hours taught, 2.5 hours taught', '$62.50', 'Pay',
            'Sample Instructor', 'The second meeting was cut short.', '-$5.00', 'Correction of the pay of $75.00',
        ]);
        $page->assertSee('href="http://localhost/admin/events/'.A::id('laser').'"', false)->assertSee('href="http://localhost/admin/people/'.A::id('second').'"', false);
        $page->assertSee('id="earning-'.A::id('fix').'"', false);
        $page->assertSee('href="http://localhost/admin/instructorPay?cursor=nextWaiting" rel="next" data-testid="nextPage" data-mh-target="listBar listResults"', false);
        $this->assertSame(['eventId' => A::id('weld'), 'limit' => '200'], $this->api->callsTo('GET', self::LIST)[1]['query']);
    }

    public function test_the_waiting_tabs_bar_draws_instructor_and_class_and_sends_each_with_the_status_kept_waiting(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([]));

        $bare = (string) $this->get('/admin/instructorPay')->assertOk()->getContent();
        $this->get('/admin/instructorPay?personId='.A::id('instructor').'&eventId='.A::id('weld'))->assertOk()->assertSee('Nothing in this list waits for approval.');

        foreach (['personId' => 'Instructor', 'eventId' => 'Class'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $bare, $label.' is on the bar from the start.');
        }
        $this->assertSame(['personId' => A::id('instructor'), 'eventId' => A::id('weld'), 'status' => 'waiting', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[1]['query']);
    }

    public function test_approve_approves_the_line_and_the_tab_is_drawn_again_without_its_row(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('pay')]));
        $this->api->answer('GET', self::LIST, 200, A::list([]));
        $path = '/api/v1/instructorEarnings/'.A::id('pay').'/approve';

        $this->get('/admin/instructorPay')->assertSee('action="http://localhost/admin/instructorPay/earnings/'.A::id('pay').'/approval" class="d-inline" data-mh-target="waitingList"', false);
        $again = $this->sendThroughReauthentication('POST', $path, 200, self::line('pay', ['status' => 'approved']), '/admin/instructorPay', 'PUT',
            '/admin/instructorPay/earnings/'.A::id('pay').'/approval', ['etag' => self::TAG], 'approveInstructorEarning', ['instructorEarningId' => A::id('pay')]);

        $again->assertRedirect('/admin/instructorPay');
        $this->get('/admin/instructorPay')->assertDontSee('data-testid="done"', false)->assertDontSee('data-testid="waitingRow"', false);
    }

    public function test_change_amount_shows_their_lines_sends_the_figure_and_the_reason_and_their_rows_leave_the_page_it_was_opened_from(): void
    {
        $this->signInHolding(self::TREASURER);
        $fix = self::line('fix', ['type' => 'correction', 'corrects' => A::id('pay'), 'reason' => 'A seat was refunded.', 'amount' => ['amount' => -1500, 'currency' => 'USD'], 'facts' => null]);
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('pay'), $fix]));
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('pay'), $fix, self::line('other', ['instructor' => ['id' => A::id('second'), 'etag' => '"r41dc8b2d3b7709735c39962e0d3462cf"', 'name' => 'Second Instructor'], 'amount' => ['amount' => 9900, 'currency' => 'USD']])]));
        $this->api->answer('GET', self::LIST, 200, A::list([]));
        $form = '/admin/instructorPay/classes/'.A::id('laser').'/earnings/'.A::id('pay').'/amount?cursor=pageTwo';

        $this->get('/admin/instructorPay?cursor=pageTwo')->assertSee('href="http://localhost'.$form.'" data-mh-modal="" data-mh-target="waitingList"', false);
        $shown = $this->get($form);
        $shown->assertSee('Sample Instructor&#039;s pay for Laser engraver basics', false)->assertSeeInOrder(['Amount', 'What Sample Instructor is to get for this class in all', 'Reason', 'Save']);
        $shown->assertSeeInOrder(['Sample Instructor&#039;s lines for this class', 'Pay: $50.00, Waiting', 'Correction of the pay of $50.00: -$15.00, Waiting'], false)->assertDontSee('$99.00');
        $this->assertMatchesRegularExpression('/id="changeAmount-amount" name="amount"\s+value=""/', (string) $shown->getContent(), 'Amount is left empty: the page adds nothing up.');
        $shown->assertSee('<input type="hidden" name="cursor" value="pageTwo">', false);
        $this->assertSame(['eventId' => A::id('laser'), 'limit' => '200'], $this->api->callsTo('GET', self::LIST)[1]['query']);

        $path = '/api/v1/instructorEarnings/'.A::id('pay').'/correct';
        $again = $this->sendThroughReauthentication('POST', $path, 201, self::line('set', ['type' => 'correction', 'corrects' => A::id('pay'), 'reason' => 'Taught an extra hour.', 'status' => 'approved']), $form, 'POST',
            '/admin/instructorPay/classes/'.A::id('laser').'/earnings/'.A::id('pay').'/corrections',
            ['etag' => self::TAG, 'amount' => '60', 'reason' => 'Taught an extra hour.', 'currency' => 'USD', 'cursor' => 'pageTwo', 'idempotencyKey' => str_repeat('e', 32)], 'correctInstructorEarning', ['instructorEarningId' => A::id('pay')]);

        $sent = $this->api->callsTo('POST', $path);
        $this->assertSame(['amount' => ['amount' => 6000, 'currency' => 'USD'], 'reason' => 'Taught an extra hour.'], $sent[1]['body']);
        $this->assertSame(str_repeat('e', 32), $sent[1]['headers']['Idempotency-Key']);
        $again->assertRedirect('/admin/instructorPay?cursor=pageTwo');
        $this->get('/admin/instructorPay?cursor=pageTwo')->assertSee('Pay approved');
        $this->assertSame('pageTwo', $this->api->callsTo('GET', self::LIST)[2]['query']['cursor']);
    }

    public function test_change_amount_sends_the_same_key_again_after_an_answer_whose_outcome_is_unknown(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([self::line('pay')]));
        $this->api->answer('POST', '/api/v1/instructorEarnings/'.A::id('pay').'/correct', 503, A::refusal('unavailable', 'The member system is not answering. It may have been saved: look before you send it again.'));
        $form = '/admin/instructorPay/classes/'.A::id('laser').'/earnings/'.A::id('pay').'/amount';
        $key = str_repeat('a', 32);

        $this->from($form)->post('/admin/instructorPay/classes/'.A::id('laser').'/earnings/'.A::id('pay').'/corrections', ['etag' => self::TAG, 'amount' => '60', 'reason' => 'x', 'currency' => 'USD', 'idempotencyKey' => $key])
            ->assertRedirect($form);

        $this->get($form)->assertSee('name="idempotencyKey" value="'.$key.'"', false);
    }

    public function test_change_amount_opens_only_for_a_person_who_may_manage_instructor_pay(): void
    {
        $this->signInHolding(['money.instructorEarning.view', 'money.instructorPayment.view']);
        $this->api->fallback('GET', self::LIST, 200, A::list([self::line('pay')]));

        $page = $this->get('/admin/instructorPay/classes/'.A::id('laser').'/earnings/'.A::id('pay').'/amount');

        $page->assertSee('You do not have permission to do that.')->assertDontSee('data-testid="changeAmountForm"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::LIST));
    }

    public function test_approve_goes_with_its_lines_own_tag_and_after_a_change_since_only_that_row_keeps_the_tag_it_sent(): void
    {
        $this->signInHolding(self::TREASURER);
        $drawn = '"r00000000000000000000000000000001"';
        $other = '"r00000000000000000000000000000002"';
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('pay', ['etag' => $drawn]), self::line('other', ['etag' => $other])]));
        $this->api->answer('POST', '/api/v1/instructorEarnings/'.A::id('pay').'/approve', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('pay', ['etag' => '"r0000000000000000000000000000beef"']), self::line('other', ['etag' => $other])]));
        $rowTag = static fn (string $html, string $word): string => preg_match('#action="[^"]*/admin/instructorPay/earnings/'.A::id($word).'/approval".*?name="etag" value="([^"]*)"#s', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = (string) $this->get('/admin/instructorPay')->assertOk()->getContent();
        $this->from('/admin/instructorPay')->put('/admin/instructorPay/earnings/'.A::id('pay').'/approval', ['etag' => $drawn])->assertRedirect('/admin/instructorPay');
        $again = (string) $this->get('/admin/instructorPay')->assertOk()->getContent();

        $this->assertSame([$drawn, $other], [$rowTag($first, 'pay'), $rowTag($first, 'other')]);
        $this->assertSame($drawn, $this->api->callsTo('POST', '/api/v1/instructorEarnings/'.A::id('pay').'/approve')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $again);
        $this->assertSame([$drawn, $other], [$rowTag($again, 'pay'), $rowTag($again, 'other')], 'The refused row keeps the tag it sent; the other carries its own.');
    }

    public function test_a_refusal_of_approve_is_drawn_in_its_row(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([self::line('pay'), self::line('other')]));
        $this->api->answer('POST', '/api/v1/instructorEarnings/'.A::id('pay').'/approve', 403, A::refusal('permissionMissing', 'You can\'t approve instructor pay.', [], 'money.instructorEarning.approve'));

        $this->from('/admin/instructorPay')->put('/admin/instructorPay/earnings/'.A::id('pay').'/approval', ['etag' => self::TAG])->assertRedirect('/admin/instructorPay');

        $page = $this->get('/admin/instructorPay');
        $rows = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $this->assertStringContainsString('You can\'t approve instructor pay.', (string) $rows->getElementById('earning-'.A::id('pay'))?->textContent);
        $this->assertStringNotContainsString('You can\'t approve instructor pay.', (string) $rows->getElementById('earning-'.A::id('other'))?->textContent);
    }

    public function test_a_refusal_of_change_amount_is_drawn_in_its_form_beside_the_amount(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::LIST, 200, A::list([self::line('pay')]));
        $this->api->answer('POST', '/api/v1/instructorEarnings/'.A::id('pay').'/correct', 400, A::refusal('malformed', 'The currency is not the line\'s.', ['amount.currency' => 'Give the amount in the line\'s currency, USD.']));
        $form = '/admin/instructorPay/classes/'.A::id('laser').'/earnings/'.A::id('pay').'/amount';

        $this->from($form)->post('/admin/instructorPay/classes/'.A::id('laser').'/earnings/'.A::id('pay').'/corrections', ['etag' => self::TAG, 'amount' => '10', 'reason' => 'x', 'currency' => 'EUR', 'idempotencyKey' => str_repeat('f', 32)])
            ->assertRedirect($form);

        $page = $this->get($form);
        $page->assertSee('data-testid="refusal"', false)->assertSee('The currency is not the line\'s.')->assertDontSee('A developer\'s message the page never shows.');
        $page->assertSee('Give the amount in the line\'s currency, USD.')->assertSee('value="10"', false);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="changeAmount-amount"/', (string) $page->getContent());
    }

    public function test_approve_and_change_amount_are_drawn_disabled_with_their_words_without_the_permission(): void
    {
        $this->signInHolding(['money.instructorEarning.view', 'money.instructorPayment.view']);
        $this->api->answer('GET', self::LIST, 200, A::list([self::line('pay')]));

        $page = $this->get('/admin/instructorPay');

        foreach (['approve', 'changeAmount'] as $testid) {
            $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary btn-sm" disabled(="")? title="'.preg_quote(NoPermission::WORDS, '#').'" data-testid="'.$testid.'">#', (string) $page->getContent());
        }
        $page->assertDontSee('/approval"', false)->assertDontSee('/amount"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/instructorPay', [PermissionKey::MoneyInstructorEarningView, PermissionKey::MoneyInstructorPaymentView], function (): void {
            $this->api->answer('GET', self::LIST, 200, A::list([self::line('pay')]));
        });
    }

    public function test_an_empty_tab_says_nothing_waits(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', self::LIST, 200, A::list([]));

        $this->get('/admin/instructorPay')->assertSee('Nothing waits for approval.')->assertDontSee('data-testid="cursorPages"', false);
    }

    public function test_the_task_list_of_instructor_pay_leads_each_item_to_its_row(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/taskLists/instructorPay/tasks', 200, A::list([[
            'id' => A::id('item'),
            'etag' => '"rf7c51e80c5e5731876580a5db3b8924b"', 'taskListKey' => 'instructorPay', 'record' => ['type' => 'instructorEarning', 'id' => A::id('pay'), 'etag' => '"ree8a92d68aad804e9ae46fd259ff2a93"'],
            'person' => A::personSummary('instructor', 'Sample Instructor'), 'since' => A::MOMENT, 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'violationReview' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'instructorEarning' => null, 'eventListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
        ]]));

        $page = $this->get('/admin/taskLists/instructorPay');

        $page->assertSee('Instructor pay to review');
        $page->assertSee('href="http://localhost/admin/instructorPay#earning-'.A::id('pay').'" data-testid="itemLeadsTo">The instructor\'s pay</a>', false);
    }
}
