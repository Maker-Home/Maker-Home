<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\BillingSwitch;

use App\ApiClient\MembershipBiller;
use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\BillingSwitch\BillerSwitchList;
use App\Http\Controllers\Admin\BillingSwitch\ListBillerSwitches;
use App\Http\Controllers\Admin\BillingSwitch\SwitchMembershipBiller;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListOrder;
use App\Support\Admin\Lists\ListRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * The Billing switch page, its Memberships tab (docs/design.md MIG-14, MIG-16, MIG-17), with the client
 * faked: the menu's entry before Shadow billing, each column of a row, each filter and the order sent as
 * the operation takes them, a row's status in the server's own words, the warning where the source
 * charged after the switch, the empty list; Refresh and Reload; Switch, offered on a row the source
 * bills, and Hand back, on a row billed here, each sent as typed with its own idempotency key, each
 * refusal drawn in its box in the server's words with the reason kept, the dialog that confirms it is
 * you, and each control drawn disabled with its words for a person who may not use it. The Switch box
 * says only what the row answers (a day to come, a day passed, and to stop renewal invoices for a row
 * renewed by hand), each way has its own form and key, and the sentence after a press follows the answer.
 * The list asks fifty a page and its pager leads on and back keeping the filters.
 * The line under the head says whether the automatic switch is on, with a link to its setting drawn disabled
 * for a person who may not change settings, and a switched row gives the reason it was switched.
 */
final class BillerSwitchScreenTest extends AdminScreenTestCase
{
    /** The list's path on the API. */
    private const string LIST = '/api/v1/billerSwitches';

    /** The page's address. */
    private const string PAGE = 'http://localhost/admin/billing-switch';

    /** The permissions of an admin who may do everything on the page. */
    private const array EVERYTHING = ['money.billerSwitch.view', 'money.billerSwitch.recordHandedOverMethods', 'money.billerSwitch.switchBiller', 'members.importRefresh.create', 'members.importRefresh.view', 'members.membership.view', 'members.freeMonthGrant.view', 'money.invoice.view', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view'];

    /** A reason the admin types. */
    private const string REASON = 'Pays by cheque at the front desk.';

    public function test_the_page_draws_each_column_and_links_each_record_for_a_person_who_may_open_it(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $this->api->respond('GET', self::LIST, 200, A::list([
            self::row('sam', 'Sample Member'),
            self::row('kai', 'Kai Example', 'here', [
                'switchedOn' => '2030-01-10', 'ready' => false,
                'firstCharge' => ['invoiceId' => A::id('kaiInvoice'), 'dueOn' => '2030-02-01', 'state' => 'paid'],
                'sourcePaymentsSinceSwitch' => [['paymentId' => A::id('kaiPayment'), 'receivedOn' => '2030-01-12', 'amount' => M::money(4500)]],
            ]),
        ], 'nextRows'));

        $page = $this->get(self::PAGE);

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Billing switch');
        $page->assertSeeInOrder(['Billing switch', 'Shadow billing']);
        $page->assertSeeInOrder(['Member', 'Plan', 'Renews at the source', 'Paid through', 'Saved card', 'Last refreshed', 'Status', 'First charge']);
        $page->assertSeeInOrder(['Sample Member', 'Sample plan', 'By hand', '31 Jan 2030', 'Saved', 'Ready', 'None yet']);
        $page->assertSeeInOrder(['Kai Example', 'Switched on 10 Jan 2030', 'Charged at the source after the switch', '12 Jan 2030, $45.00', '1 Feb 2030, Paid']);
        $page->assertSee('href="http://localhost/admin/memberships/'.A::id('samMembership').'"', false);
        $page->assertSee('href="http://localhost/admin/invoices/'.A::id('kaiInvoice').'" data-testid="firstChargeInvoice"', false);
        $page->assertSee('href="http://localhost/admin/payments/'.A::id('kaiPayment').'" data-testid="sourcePayment"', false);
        $page->assertSee('href="http://localhost/admin/billing-switch?cursor=nextRows"', false);
        $this->assertSame(['limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query'], 'It opens on every membership.');
        $page->assertDontSee('Wild Apricot');
    }

    public function test_the_list_pages_at_fifty_and_its_pager_leads_on_and_back_keeping_the_filters(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, ['totalSize' => 160, 'items' => [self::row('sam', 'Sample Member')], 'previousCursor' => 'firstRows', 'nextCursor' => 'thirdRows']);

        $page = $this->get(self::PAGE.'?ready=yes&cursor=secondRows');

        $this->assertSame(['ready' => 'true', 'cursor' => 'secondRows', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $page->assertSee('160 total');
        $page->assertSee('href="http://localhost/admin/billing-switch?ready=yes&amp;cursor=thirdRows"', false);
        $page->assertSee('href="http://localhost/admin/billing-switch?ready=yes&amp;cursor=firstRows"', false);
        $page->assertSee('href="http://localhost/admin/billing-switch?ready=yes"', false);
    }

    public function test_a_person_who_may_not_open_the_records_reads_them_as_words(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('kai', 'Kai Example', 'here', [
            'switchedOn' => '2030-01-10', 'ready' => false,
            'firstCharge' => ['invoiceId' => A::id('kaiInvoice'), 'dueOn' => '2030-02-01', 'state' => 'open'],
            'sourcePaymentsSinceSwitch' => [['paymentId' => A::id('kaiPayment'), 'receivedOn' => '2030-01-12', 'amount' => M::money(4500)]],
        ])]));

        $page = $this->get(self::PAGE)->assertOk();

        $page->assertSeeInOrder(['Kai Example', '12 Jan 2030, $45.00', '1 Feb 2030, Unpaid']);
        $page->assertDontSee('/admin/memberships/', false)->assertDontSee('/admin/invoices/', false)->assertDontSee('/admin/payments/', false);
    }

    public function test_a_row_that_is_not_ready_says_each_of_the_servers_sentences(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member', 'importSource', ['ready' => false, 'sourceRenewal' => 'automatic', 'notReadyReasons' => [
            ['code' => 'sourceRecordStale', 'message' => 'You can\'t switch this membership until it has been refreshed from the source in the last 15 minutes.'],
            ['code' => 'sourceStillRenews', 'message' => 'You can\'t switch this membership while the source still renews it automatically. Stop the automatic renewal there, then refresh it.'],
        ], 'lastBroughtAt' => null, 'savedMethod' => false])]));

        $status = self::rowOf((string) $this->get(self::PAGE)->assertOk()->getContent(), 'sam');

        $this->assertMatchesRegularExpression('#Not ready:</span>\s*<ul class="small mb-0 ps-3" data-testid="switchReasons">\s*<li>You can\'t switch this membership until it has been refreshed from the source in the last 15 minutes.</li>\s*<li>You can\'t switch this membership while the source still renews it automatically.#', $status);
        $this->assertStringContainsString('Automatically', $status);
        $this->assertMatchesRegularExpression('#data-testid="switchSavedCard" data-label="Saved card">None<#', $status);
        $this->assertMatchesRegularExpression('#data-testid="switchRefreshed" data-label="Last refreshed">\s*Never\s*<#', $status);
    }

    public function test_the_lists_declaration_is_registered_and_each_filter_and_the_order_are_asked_as_the_operation_takes_them(): void
    {
        $list = app(ListRegistry::class)->named(BillerSwitchList::ROUTE, BillerSwitchList::OPERATION);
        $this->assertEquals(BillerSwitchList::declaration(), $list);
        $this->assertSame(
            [['billedBy', 'Biller', ['importSource' => 'At the source', 'here' => 'Here']], ['ready', 'Ready', ['yes' => 'Ready', 'no' => 'Not ready']], ['sourceRenewal', 'Renews at the source', ['automatic' => 'Automatically', 'byHand' => 'By hand', 'unknown' => 'Not said']]],
            array_map(static fn (ListFilter $filter): array => [$filter->field, $filter->label, $filter->choices], $list->filters),
        );
        $this->assertSame(['paidThrough'], array_map(static fn (ListOrder $order): string => $order->value, $list->orders));

        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([]));

        $html = (string) $this->get(self::PAGE.'?billedBy=importSource&ready=no&sourceRenewal=unknown&sort=paidThrough')->assertOk()->getContent();

        $this->assertSame(['billedBy' => 'importSource', 'ready' => 'false', 'sourceRenewal' => 'unknown', 'sort' => 'paidThrough', 'limit' => '50', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $this->assertStringContainsString('>Biller: At the source<', $html);
        $this->assertStringContainsString('>Ready: Not ready<', $html);
        $this->assertStringContainsString('>Renews at the source: Not said<', $html);
        $this->assertStringContainsString('No row fits these filters.', $html);
    }

    public function test_an_empty_list_says_no_membership_is_billed_at_the_source(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([]));

        $this->get(self::PAGE)->assertOk()->assertSee('No membership is billed at the source.');
    }

    /**
     * @param  list<string>  $settings  The settings permissions the person holds.
     * @param  ?bool  $on  What the setting answers; null where it is not asked.
     */
    #[DataProvider('automaticSwitchLines')]
    public function test_the_line_under_the_head_says_whether_the_automatic_switch_is_on_with_a_link_to_its_setting(array $settings, ?bool $on, string $line, bool $linked): void
    {
        $this->signInHolding(['money.billerSwitch.view', ...$settings]);
        $setting = '/api/v1/settings/'.ListBillerSwitches::AUTOMATIC_SWITCH_SETTING;
        if ($on !== null) {
            $this->api->respond('GET', $setting, 200, self::automaticSetting($on));
        }
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('kai', 'Kai Example', 'here', ['switchedOn' => '2030-01-10', 'ready' => false, 'billerReason' => 'Switched automatically'])]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertCount($on === null ? 0 : 1, $this->api->callsTo('GET', $setting), 'The setting is asked only of a person who may read settings.');
        $this->assertMatchesRegularExpression('#<p data-testid="automaticSwitch">'.preg_quote($line, '#').'</p>#', $html);
        $link = '<a class="btn btn-outline-primary" href="http://localhost/admin/settings/'.ListBillerSwitches::AUTOMATIC_SWITCH_SETTING.'" data-testid="automaticSwitchSetting">';
        if ($linked) {
            $this->assertStringContainsString($link, $html);
        } else {
            $this->assertStringNotContainsString($link, $html);
            $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary" disabled title="You do not have permission for this." data-testid="automaticSwitchSetting">Automatic switch setting#', $html);
        }
        $this->assertMatchesRegularExpression('#Switched on 10 Jan 2030</span>\s*<p class="small mb-0" data-testid="switchReason">Switched automatically</p>#', self::rowOf($html, 'kai'));
    }

    /**
     * The setting of the automatic switch, as the API answers it.
     *
     * @param  bool  $on  Whether it is on.
     * @return array<string, mixed>
     */
    private static function automaticSetting(bool $on): array
    {
        return ['key' => ListBillerSwitches::AUTOMATIC_SWITCH_SETTING, 'etag' => '"r1c0ffee0000000000000000000000000"', 'secret' => false, 'isSet' => $on, 'type' => 'boolean', 'group' => 'sysSettings', 'pluginCapability' => null, 'transportSetting' => null, 'itemType' => null, 'keyed' => false, 'value' => $on, 'updatedAt' => A::MOMENT, 'default' => false];
    }

    /**
     * The line for a person who may change settings, one who may only read them, and one who may not.
     *
     * @return array<string, array{list<string>, ?bool, string, bool}>
     */
    public static function automaticSwitchLines(): array
    {
        return [
            'on' => [['system.setting.view', 'system.setting.edit'], true, 'The automatic switch is on: each hour, every membership that is ready is switched to billing here.', true],
            'off' => [['system.setting.view'], false, 'The automatic switch is off: each membership is switched by an admin.', false],
            'not shown' => [[], null, 'You can&#039;t see whether the automatic switch is on.', false],
        ];
    }

    public function test_refresh_starts_a_refresh_of_the_member_in_place_and_the_row_offers_reload(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $refresh = '/api/v1/people/'.A::id('samMember').'/importRefreshes';
        $this->api->respond('POST', $refresh, 202, self::startedRun());
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member'), self::row('kai', 'Kai Example')]));
        $from = self::PAGE.'?billedBy=importSource';

        $this->call('POST', '/admin/billing-switch/people/'.A::id('samMember').'/import-refresh', ['membershipId' => A::id('samMembership')], [], [], InPlace::pressed(ListBillerSwitches::ROWS, $from))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $from);
        $html = (string) $this->get($from, InPlace::read(ListBillerSwitches::ROWS))->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('POST', $refresh));
        $rows = InPlace::part($html, ListBillerSwitches::ROWS);
        $this->assertSame(1, substr_count($rows, 'Refreshing from the source. Reload the row in a moment.'), 'Only the row refreshed says so.');
        $this->assertMatchesRegularExpression('#href="'.preg_quote($from, '#').'" data-mh-target="listResults" data-testid="switchReload">Reload</a>#', $rows);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Refresh started', $html);
    }

    public function test_a_refused_refresh_is_drawn_in_its_row_in_the_servers_words(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $refresh = '/api/v1/people/'.A::id('samMember').'/importRefreshes';
        $this->api->respond('POST', $refresh, 409, A::refusal('runInProgress', 'An import from the source is running now. Try again when it is done.'));
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member')]));

        $this->from(self::PAGE)->post('/admin/billing-switch/people/'.A::id('samMember').'/import-refresh', ['membershipId' => A::id('samMembership')])->assertRedirect(self::PAGE);
        $row = self::rowOf((string) $this->get(self::PAGE)->getContent(), 'sam');

        $this->assertStringContainsString('An import from the source is running now. Try again when it is done.', $row);
        $this->assertStringNotContainsString('switchRefreshing', $row);
    }

    public function test_switch_is_offered_on_a_row_the_source_bills_and_hand_back_on_a_row_billed_here_each_saying_what_follows(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member'), self::row('kai', 'Kai Example', 'here', ['switchedOn' => '2030-01-10', 'ready' => false])]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $sam = self::rowOf($html, 'sam');
        $kai = self::rowOf($html, 'kai');

        $this->assertStringContainsString('data-testid="switchHere"', $sam);
        $this->assertStringNotContainsString('data-testid="handBack"', $sam);
        $this->assertStringContainsString('Switch Sample Member\'s membership to billing here', $sam);
        $this->assertMatchesRegularExpression('#Paid through at the source</dt>\s*<dd class="col-6">31 Jan 2030</dd>\s*<dt class="col-6">Renews at the source</dt>\s*<dd class="col-6">By hand</dd>\s*<dt class="col-6">Saved card</dt>\s*<dd class="col-6">Saved</dd>#', $sam);
        $this->assertStringContainsString('Needed when no card is saved.', $sam);
        $this->assertStringContainsString('data-mh-target="listResults"', $sam);
        $this->assertStringContainsString('name="billedBy" value="here"', $sam);

        $this->assertStringContainsString('data-testid="handBack"', $kai);
        $this->assertStringNotContainsString('data-testid="switchHere"', $kai);
        $this->assertStringContainsString('Hand Kai Example\'s membership back to the source', $kai);
        $this->assertStringContainsString('Turn its automatic renewal back on at the source afterwards.', $kai);
        $this->assertStringContainsString('name="billedBy" value="importSource"', $kai);
        $this->assertMatchesRegularExpression('#<label class="form-label required" for="'.preg_quote('biller-'.A::id('kaiMembership').'-importSource', '#').'-reason">Reason</label>#', $kai);

        preg_match_all('/name="'.IdempotencyKeys::FIELD.'" value="([0-9a-f]{32})"/', $html, $keys);
        $this->assertCount(2, array_unique($keys[1]), 'Each form carries its own key.');
    }

    public function test_the_switch_box_says_the_first_term_the_row_answers_for_a_day_to_come_a_day_passed_and_a_term_billed_short(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $this->api->respond('GET', self::LIST, 200, A::list([
            self::row('sam', 'Sample Member', 'importSource', ['sourceRenewal' => 'unknown', 'firstTerm' => self::firstTerm('2030-02-01', false, false, 'savedMethod')]),
            self::row('kai', 'Kai Example', 'importSource', ['paidThrough' => '2030-01-10', 'sourceRenewal' => 'unknown', 'firstTerm' => self::firstTerm('2030-01-11', true, true, 'savedMethod')]),
            self::row('ana', 'Ana Example', 'importSource', ['paidThrough' => null, 'sourceRenewal' => 'unknown']),
        ]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertSame([
            'The source says it is paid through 31 Jan 2030.', 'The switch itself charges nothing.', 'Its first term here falls due on 1 Feb 2030.',
            'It is charged to the payer\'s saved payment method.',
        ], self::whatFollows($html, 'sam'), 'A day to come.');
        $this->assertSame([
            'The source says it is paid through 10 Jan 2030.', 'The switch itself charges nothing.', 'Its first term here fell due on 11 Jan 2030, so the next billing run bills it.',
            'That term is billed only up to the account\'s billing day, so it falls into step with the account\'s other memberships.', 'It is charged to the payer\'s saved payment method.',
        ], self::whatFollows($html, 'kai'), 'A day passed, billed short into step.');
        $this->assertSame(['The source gives no day it is paid through.', 'The switch itself charges nothing.'], self::whatFollows($html, 'ana'), 'With no first term answered, none is said.');
    }

    public function test_the_switch_box_says_how_the_first_term_is_paid_each_way(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $ways = [
            'invoice' => 'It is invoiced, and the payer is told. Nothing is charged.',
            'noSavedMethod' => 'It is invoiced. The payer has no saved payment method, so it is followed up as a failed payment.',
            'savedMethod' => 'It is charged to the payer\'s saved payment method.',
        ];
        $unbilled = [
            'subscription' => 'The payer\'s subscription at their payment company pays it. Nothing is billed here.',
            'notRenewed' => 'It does not renew here, so nothing is billed.',
            'lapsed' => 'The membership has lapsed, so nothing is billed until it is renewed.',
        ];
        $words = ['sam', 'kai', 'ana', 'lee', 'max', 'zed'];
        $rows = [];
        foreach ([...array_keys($ways), ...array_keys($unbilled)] as $n => $paidBy) {
            $rows[] = self::row($words[$n], 'Example '.$words[$n], 'importSource', ['sourceRenewal' => 'unknown', 'firstTerm' => self::firstTerm('2030-02-01', false, false, $paidBy)]);
        }
        $this->api->respond('GET', self::LIST, 200, A::list($rows));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        foreach (array_values($ways) as $n => $line) {
            $this->assertSame($line, self::whatFollows($html, $words[$n])[3]);
        }
        foreach (array_values($unbilled) as $n => $line) {
            $this->assertSame(['The source says it is paid through 31 Jan 2030.', 'The switch itself charges nothing.', $line], self::whatFollows($html, $words[count($ways) + $n]), 'Where nothing is billed, no day it falls due is said.');
        }
    }

    public function test_the_switch_box_of_a_row_the_source_renews_by_hand_says_to_stop_its_renewal_invoices_there(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member'), self::row('kai', 'Kai Example', 'importSource', ['sourceRenewal' => 'automatic', 'ready' => false])]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertContains('Stop its renewal invoices at the source, so it is not billed there too.', self::whatFollows($html, 'sam'));
        $this->assertNotContains('Stop its renewal invoices at the source, so it is not billed there too.', self::whatFollows($html, 'kai'));
    }

    public function test_switch_and_hand_back_have_a_form_name_each_so_a_kept_key_never_goes_with_the_other_press(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $key = str_repeat('9', 32);
        $this->api->respond('POST', '/api/v1/memberships/'.A::id('samMembership').'/switchBiller', 503, A::refusal('unavailable', 'The member system is busy. Look before you send it again.'));
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member', 'here', ['switchedOn' => '2030-01-15', 'ready' => false])]));

        $this->from(self::PAGE)->put('/admin/billing-switch/memberships/'.A::id('samMembership').'/biller', ['billedBy' => 'here', 'reason' => '', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => $key])->assertRedirect(self::PAGE);
        $sam = self::rowOf((string) $this->get(self::PAGE)->getContent(), 'sam');

        $this->assertStringContainsString('id="biller-'.A::id('samMembership').'-importSource-reason"', $sam, 'Hand back is the form biller-{id}-importSource.');
        $this->assertStringNotContainsString($key, $sam, 'The key kept for Switch is not drawn into Hand back.');
        $this->assertSame('biller-'.A::id('samMembership').'-here', SwitchMembershipBiller::form(A::id('samMembership'), MembershipBiller::Here));
    }

    public function test_the_sentence_after_a_press_is_chosen_by_who_bills_it_in_the_answer(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $this->api->respond('POST', '/api/v1/memberships/'.A::id('samMembership').'/switchBiller', 200, self::row('sam', 'Sample Member', 'importSource'));

        $this->from(self::PAGE)->put('/admin/billing-switch/memberships/'.A::id('samMembership').'/biller', ['billedBy' => 'here', 'reason' => '', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => str_repeat('8', 32)])
            ->assertRedirect(self::PAGE)->assertSessionMissing('admin.done');
        $this->assertSame('Sample Member\'s membership is billed at the source again. Turn its automatic renewal back on there.', session('admin.kept.'.SwitchMembershipBiller::HANDED_BACK)['words'] ?? null, 'The rows drawn again say what is left to do at the source.');
    }

    public function test_switch_sends_here_with_the_reason_as_typed_and_its_key_in_place_and_without_a_reason_sends_none(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $put = '/api/v1/memberships/'.A::id('samMembership').'/switchBiller';
        $this->api->respond('POST', $put, 200, self::row('sam', 'Sample Member', 'here', ['switchedOn' => '2030-01-15', 'ready' => false]));
        $this->api->respond('POST', $put, 200, self::row('sam', 'Sample Member', 'here', ['switchedOn' => '2030-01-15', 'ready' => false]));
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member', 'here', ['switchedOn' => '2030-01-15', 'ready' => false])]));
        $from = self::PAGE.'?ready=yes';
        $key = str_repeat('a', 32);

        $this->call('PUT', '/admin/billing-switch/memberships/'.A::id('samMembership').'/biller', ['billedBy' => 'here', 'reason' => '  '.self::REASON.' ', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => $key], [], [], InPlace::pressed(ListBillerSwitches::ROWS, $from))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $from);
        $html = (string) $this->get($from, InPlace::read(ListBillerSwitches::ROWS))->assertOk()->getContent();
        $this->from($from)->put('/admin/billing-switch/memberships/'.A::id('samMembership').'/biller', ['billedBy' => 'here', 'reason' => '', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => str_repeat('b', 32)])->assertRedirect($from);

        $sent = $this->api->callsTo('POST', $put);
        $this->assertSame(['billedBy' => 'here', 'reason' => self::REASON], $sent[0]['body']);
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key']);
        $this->assertSame(['billedBy' => 'here'], $sent[1]['body'], 'No reason typed, none sent.');
        $this->assertStringContainsString('Switched on 15 Jan 2030', InPlace::part($html, ListBillerSwitches::ROWS));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    /**
     * Each refusal a switch to here can meet, as the server answers it.
     *
     * @return array<string, array{int, string, string, array<string, string>}>
     */
    public static function switchRefusals(): array
    {
        $paidThrough = 'You can\'t switch this membership until the source gives the last day it is paid through. Set it there, then refresh it.';

        return [
            'not refreshed' => [409, 'sourceRecordStale', 'You can\'t switch this membership until it has been refreshed from the source in the last 15 minutes.', []],
            'still renews' => [422, 'sourceStillRenews', 'You can\'t switch this membership while the source still renews it automatically. Stop the automatic renewal there, then refresh it.', []],
            'no card' => [422, 'noSavedMethod', 'You can\'t switch this membership until the payer saves a card here, or you give a reason.', []],
            'import running' => [409, 'runInProgress', 'You can\'t switch this membership while an import from the source is running. Try again when it is done.', []],
            'no paid day' => [400, 'invalidArgument', $paidThrough, ['membership' => $paidThrough]],
        ];
    }

    /**
     * @param  array<string, string>  $fields  The fields the refusal names.
     */
    #[DataProvider('switchRefusals')]
    public function test_each_refusal_of_a_switch_is_drawn_in_its_open_box_in_the_servers_words_with_the_reason_kept(int $status, string $code, string $message, array $fields): void
    {
        $this->signInHolding(self::EVERYTHING);
        $this->api->respond('POST', '/api/v1/memberships/'.A::id('samMembership').'/switchBiller', $status, A::refusal($code, $message, $fields));
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member'), self::row('kai', 'Kai Example')]));

        $this->from(self::PAGE)->put('/admin/billing-switch/memberships/'.A::id('samMembership').'/biller', ['billedBy' => 'here', 'reason' => self::REASON, 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => str_repeat('c', 32)])->assertRedirect(self::PAGE);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $sam = self::rowOf($html, 'sam');
        $kai = self::rowOf($html, 'kai');

        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="switchHere-'.A::id('samMembership').'" data-mh-confirm-action="" data-testid="switchHere" open="" data-mh-confirm-action-opens="">#', $sam, 'The box is drawn open.');
        $this->assertStringContainsString($message, $sam, 'The refusal is said in the server\'s words.');
        $this->assertStringContainsString('>'.self::REASON.'</textarea>', $sam, 'The reason is kept.');
        $this->assertStringNotContainsString($message, $kai, 'It is drawn in its own row alone.');
        $this->assertStringNotContainsString('data-mh-confirm-action-opens', $kai, 'The other row\'s box stays closed.');
    }

    public function test_switch_sends_its_rows_tag_and_a_change_since_is_drawn_in_its_open_box_keeping_the_tag_sent(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $drawn = '"l00000000000000000000000000000001"';
        $this->api->respond('GET', self::LIST, 200, A::list([['etag' => $drawn] + self::row('sam', 'Sample Member')]));
        $this->api->respond('POST', '/api/v1/memberships/'.A::id('samMembership').'/switchBiller', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $this->api->respond('GET', self::LIST, 200, A::list([['etag' => '"l0000000000000000000000000000beef"'] + self::row('sam', 'Sample Member')]));
        $tagOf = static fn (string $row): string => preg_match('#name="etag" value="([^"]*)"#', $row, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = self::rowOf((string) $this->get(self::PAGE)->assertOk()->getContent(), 'sam');
        $this->from(self::PAGE)->put('/admin/billing-switch/memberships/'.A::id('samMembership').'/biller', ['billedBy' => 'here', 'reason' => self::REASON, 'etag' => $drawn, IdempotencyKeys::FIELD => str_repeat('a', 32)])->assertRedirect(self::PAGE);
        $sam = self::rowOf((string) $this->get(self::PAGE)->assertOk()->getContent(), 'sam');

        $this->assertSame($drawn, $tagOf($first));
        $this->assertSame($drawn, $this->api->callsTo('POST', '/api/v1/memberships/'.A::id('samMembership').'/switchBiller')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('data-mh-confirm-action-opens=""', $sam, 'The box is drawn open.');
        $this->assertStringContainsString(self::CHANGED_SINCE, $sam, 'The refusal is said in the server\'s words.');
        $this->assertStringContainsString('>'.self::REASON.'</textarea>', $sam, 'The reason is kept.');
        $this->assertSame($drawn, $tagOf($sam), 'The refused form keeps the tag it sent.');
    }

    public function test_a_switch_whose_answer_was_lost_keeps_its_key_for_the_next_press(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $this->api->respond('POST', '/api/v1/memberships/'.A::id('samMembership').'/switchBiller', 503, A::refusal('unavailable', 'The member system is busy. Look before you send it again.'));
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member')]));
        $key = str_repeat('d', 32);

        $this->from(self::PAGE)->put('/admin/billing-switch/memberships/'.A::id('samMembership').'/biller', ['billedBy' => 'here', 'reason' => '', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => $key])->assertRedirect(self::PAGE);

        $this->assertStringContainsString('name="'.IdempotencyKeys::FIELD.'" value="'.$key.'"', self::rowOf((string) $this->get(self::PAGE)->getContent(), 'sam'));
    }

    public function test_a_hand_back_the_server_asks_to_confirm_opens_the_dialog_and_is_sent_again_as_typed(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $put = '/api/v1/memberships/'.A::id('kaiMembership').'/switchBiller';

        $again = $this->sendThroughReauthentication(
            'POST', $put, 200, self::row('kai', 'Kai Example', 'importSource', ['billerReason' => self::REASON]),
            self::PAGE, 'PUT', '/admin/billing-switch/memberships/'.A::id('kaiMembership').'/biller',
            ['billedBy' => 'importSource', 'reason' => self::REASON, 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => str_repeat('e', 32)], 'switchMembershipBiller', ['membershipId' => A::id('kaiMembership')],
        );

        $again->assertRedirect(self::PAGE);
        $this->assertSame(['billedBy' => 'importSource', 'reason' => self::REASON], $this->api->callsTo('POST', $put)[1]['body']);
    }

    public function test_hand_back_sends_the_source_with_the_reason_and_without_one_is_refused_beside_the_field(): void
    {
        $this->signInHolding(self::EVERYTHING);
        $put = '/api/v1/memberships/'.A::id('kaiMembership').'/switchBiller';
        $handed = self::row('kai', 'Kai Example', 'importSource', ['billerReason' => self::REASON]);
        $this->api->respond('POST', $put, 200, $handed);
        $this->api->respond('POST', $put, 400, A::refusal('invalidArgument', 'You can\'t hand this membership back without a reason.', ['reason' => 'You can\'t hand this membership back without a reason.']));
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('kai', 'Kai Example', 'here', ['switchedOn' => '2030-01-10', 'ready' => false])]));
        $action = '/admin/billing-switch/memberships/'.A::id('kaiMembership').'/biller';

        $this->from(self::PAGE)->put($action, ['billedBy' => 'importSource', 'reason' => self::REASON, 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => str_repeat('f', 32)])
            ->assertRedirect(self::PAGE)->assertSessionMissing('admin.done');
        $this->from(self::PAGE)->put($action, ['billedBy' => 'importSource', 'reason' => '', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => str_repeat('0', 32)])->assertRedirect(self::PAGE);
        $kai = self::rowOf((string) $this->get(self::PAGE)->getContent(), 'kai');

        $sent = $this->api->callsTo('POST', $put);
        $this->assertSame(['billedBy' => 'importSource', 'reason' => self::REASON], $sent[0]['body']);
        $this->assertSame(['billedBy' => 'importSource'], $sent[1]['body'], 'A hand-back with no reason is sent, and the server refuses it.');
        $this->assertStringContainsString('data-mh-confirm-action-opens', $kai);
        $this->assertMatchesRegularExpression('#<textarea class="form-control is-invalid" id="biller-'.A::id('kaiMembership').'-importSource-reason" name="reason" rows="3" required="" aria-invalid="true"#', $kai);
        $this->assertStringContainsString('You can\'t hand this membership back without a reason.', $kai);
    }

    public function test_switch_hand_back_and_refresh_are_drawn_disabled_with_their_words_for_a_person_who_may_not_use_them(): void
    {
        $this->signInHolding(['money.billerSwitch.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member'), self::row('kai', 'Kai Example', 'here', ['switchedOn' => '2030-01-10', 'ready' => false])]));

        $rows = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ListBillerSwitches::ROWS);

        InPlace::assertDisabledIn($rows, 'switchHere', 'Needs permission to switch billing');
        InPlace::assertDisabledIn($rows, 'handBack', 'Needs permission to switch billing');
        InPlace::assertDisabledIn($rows, 'switchRefresh');
        $this->assertStringNotContainsString('<form', $rows);
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MoneyBillerSwitchView], function (): void {
            $this->api->respond('GET', '/api/v1/settings/'.ListBillerSwitches::AUTOMATIC_SWITCH_SETTING, 200, self::automaticSetting(true));
            $this->api->respond('GET', self::LIST, 200, A::list([self::row('sam', 'Sample Member'), self::row('kai', 'Kai Example', 'here', ['switchedOn' => '2030-01-10', 'ready' => false])]));
        });
    }

    public function test_the_menu_draws_billing_switch_disabled_for_a_person_who_may_not_view_the_switch(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->respond('GET', self::LIST, 403, A::refusal('permissionMissing', 'You may not view the billing switch. Ask for a role that holds the permission.', permission: 'money.billerSwitch.view'));

        $page = $this->get(self::PAGE);

        self::assertMenuDisables($page, 'Billing switch');
        $page->assertSee('You may not view the billing switch. Ask for a role that holds the permission.');
    }

    /**
     * One row of the list.
     *
     * @param  string  $word  Its ids' word.
     * @param  string  $name  Its member's name.
     * @param  string  $billedBy  Who bills it.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function row(string $word, string $name, string $billedBy = 'importSource', array $fields = []): array
    {
        $member = A::personSummary($word.'Member', $name);

        return [
            'etag' => '"r13590bda3f1b20600a1e9b1ed3f89cb9"',
            'membership' => ['id' => A::id($word.'Membership'), 'etag' => '"r5a5d12da90d52fb7d473896a5636695a"', 'person' => $member, 'plan' => ['id' => A::id('plan'), 'etag' => '"rf89624c71d81cccff76f72e0a3ba00a7"', 'name' => 'Sample plan']],
            'payer' => $member, 'billedBy' => $billedBy, 'paidThrough' => '2030-01-31', 'lastBroughtAt' => A::MOMENT, 'sourceRenewal' => 'byHand',
            'renewsByInvoice' => false, 'savedMethod' => true, 'ready' => true, 'notReadyReasons' => [], 'switchedOn' => null, 'billerReason' => null,
            'firstCharge' => null, 'firstTerm' => null, 'sourcePaymentsSinceSwitch' => [], ...$fields,
        ];
    }

    /**
     * What a row says a switch would lead to, as the API answers it.
     *
     * @param  string  $dueOn  The day its first term here falls due.
     * @param  bool  $billedAtNextRun  Whether the next billing run bills it.
     * @param  bool  $prorated  Whether it is billed only up to the account's billing day.
     * @param  string  $paidBy  How it is paid.
     * @return array<string, mixed>
     */
    private static function firstTerm(string $dueOn, bool $billedAtNextRun, bool $prorated, string $paidBy): array
    {
        return ['dueOn' => $dueOn, 'billedAtNextRun' => $billedAtNextRun, 'billingDay' => $dueOn, 'prorated' => $prorated, 'paidBy' => $paidBy];
    }

    /**
     * A run that refreshes one person, as the API answers it once started.
     *
     * @return array<string, mixed>
     */
    private static function startedRun(): array
    {
        return [
            'id' => A::id('run'),
            'etag' => '"r96d001cfd9f70a0fe1d80f2de5da26fc"', 'pluginId' => 'sampleSource', 'dryRun' => false, 'personId' => A::id('samMember'), 'state' => 'waiting', 'startedByPersonId' => null,
            'startedAt' => null, 'finishedAt' => null, 'comparison' => [], 'unplacedCount' => 0, 'possibleDuplicateCount' => 0, 'failure' => null,
            'madeCount' => 0, 'changedCount' => 0, 'unchangedCount' => 0, 'refusedCount' => 0, 'settledCount' => 0, 'startedByIntegrationKey' => null, 'type' => 'full', 'changedSince' => null,
        ];
    }

    /**
     * One row of the page as it was drawn, by its membership's word.
     *
     * @param  string  $html  The page.
     * @param  string  $word  The row's ids' word.
     */
    private static function rowOf(string $html, string $word): string
    {
        $start = strpos($html, '<tr id="switch-'.A::id($word.'Membership').'"');
        self::assertNotFalse($start, 'The page draws the row of '.$word.'.');
        $end = strpos($html, '</tr>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /**
     * What one row's Switch box says follows, line by line.
     *
     * @param  string  $html  The page.
     * @param  string  $word  The row's ids' word.
     * @return list<string>
     */
    private static function whatFollows(string $html, string $word): array
    {
        $row = self::rowOf($html, $word);
        $start = strpos($row, 'data-testid="switchNext"');
        self::assertNotFalse($start, 'The row of '.$word.' says what follows.');
        $end = strpos($row, '</div>', $start);
        preg_match_all('#<p>(.*?)</p>#s', substr($row, $start, (int) $end - $start), $lines);

        return array_map(static fn (string $line): string => html_entity_decode(trim($line), ENT_QUOTES), $lines[1]);
    }
}
