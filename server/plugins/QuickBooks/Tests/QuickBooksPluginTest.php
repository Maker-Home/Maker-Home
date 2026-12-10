<?php

declare(strict_types=1);

namespace Plugins\QuickBooks\Tests;

use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\AccountingFeedEntry;
use App\Contracts\Capabilities\AccountingLine;
use App\Contracts\Capabilities\AccountingParty;
use App\Contracts\Capabilities\AccountingPayoutItem;
use App\Contracts\Capabilities\AccountingPosted;
use App\Contracts\Capabilities\AccountingReceipt;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingVoided;
use App\Contracts\Capabilities\OAuthReturn;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\SettingChoice;
use App\Enums\Accounting\AccountingPayeeType;
use App\Enums\Accounting\AccountingRecordType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Support\Refusal;
use Plugins\QuickBooks\QuickBooksApi;
use Plugins\QuickBooks\QuickBooksConnection;
use Plugins\QuickBooks\QuickBooksPlugin;
use Plugins\QuickBooks\QuickBooksPostings;
use Tests\Support\Integrations\Conformance\AccountingExporterInterfaceConformance;

/**
 * The QuickBooks Online plugin against the recorded company (docs/design.md QBO-1 to QBO-10, PAY-15): it
 * passes the accounting plugin's conformance suite; it connects by the code that comes back and keeps its
 * tokens as secrets, renewing the access token a minute before it ends and keeping the refresh token each
 * renewal answers; it posts each type of record as the requirements give it, finds an earlier try's object by
 * its short key, waits for a person where a mapping is unset, a reference is gone or a vendor's name is in
 * use, and sends no address and no tax id. Each claim the sandbox must still confirm has a test of its own,
 * named sandbox-pending, written against the recorded company as Intuit's documentation gives it.
 */
final class QuickBooksPluginTest extends AccountingExporterInterfaceConformance
{
    private QuickBooksHarness $harness;

    /**
     * A harness of its own for each test.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->harness = new QuickBooksHarness;
    }

    /**
     * The plugin, connected, mapped to the recorded company's lists.
     */
    #[\Override]
    protected function exporter(): AccountingExporterInterface
    {
        return $this->harness->connected();
    }

    /**
     * Connect sends the admin to intuit for the accounting scope alone.
     */
    public function test_connect_sends_the_admin_to_intuit_for_the_accounting_scope_alone(): void
    {
        $address = $this->harness->plugin()->authorizationAddress('state-1234', 'https://frontend.example/admin/plugins/qb/connection');

        $this->assertIsString($address);
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith(QuickBooksApi::AUTHORIZE.'?', $address);
        $this->assertSame(['client_id' => RecordedQuickBooks::CLIENT_ID, 'response_type' => 'code', 'scope' => 'com.intuit.quickbooks.accounting', 'redirect_uri' => 'https://frontend.example/admin/plugins/qb/connection', 'state' => 'state-1234'], $query);
        $refused = $this->harness->plugin(['clientId' => null])->authorizationAddress('state-1234', 'https://frontend.example/back');
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::SettingsNeeded, $refused->code);
    }

    /**
     * The code is exchanged and the tokens kept as secrets with the company.
     */
    public function test_the_code_is_exchanged_and_the_tokens_kept_as_secrets_with_the_company(): void
    {
        $plugin = $this->harness->connected();

        $this->assertTrue($plugin->connected());
        $this->assertSame(RecordedQuickBooks::REALM, $this->harness->store->get(QuickBooksConnection::REALM));
        $this->assertSame('refresh-1', $this->harness->store->getSecret(QuickBooksConnection::REFRESH));
        $this->assertNull($this->harness->store->get(QuickBooksConnection::REFRESH), 'A token is a secret of the store, and never a plain value.');
        $refused = $this->harness->plugin()->finishConnection(new OAuthReturn('spent-code', 'https://frontend.example/back', ['realmId' => RecordedQuickBooks::REALM]));
        $this->assertInstanceOf(Refusal::class, $refused);
    }

    /**
     * The access token is renewed a minute before it ends and each renewal keeps the new refresh token.
     */
    public function test_the_access_token_is_renewed_a_minute_before_it_ends_and_each_renewal_keeps_the_new_refresh_token(): void
    {
        $plugin = $this->harness->connected();
        $plugin->post($this->payment('payment:renew-one', 'PostingRenew00000000001'));
        $this->harness->clock->advance(3600 - 61);
        $plugin->post($this->payment('payment:renew-two', 'PostingRenew00000000002'));
        $renewalsBefore = $this->harness->quickBooks->renewals;
        $this->harness->clock->advance(2);
        $plugin->post($this->payment('payment:renew-three', 'PostingRenew00000000003'));

        $this->assertSame([0, 1], [$renewalsBefore, $this->harness->quickBooks->renewals]);
        $this->assertSame($this->harness->quickBooks->refreshToken, $this->harness->store->getSecret(QuickBooksConnection::REFRESH));
        $this->assertTrue($plugin->renewConnection());
        $this->assertSame(2, $this->harness->quickBooks->renewals, 'The weekly renewal renews whatever the token\'s time.');
    }

    /**
     * A refused renewal shows as not connected, and what waits is tried again.
     */
    public function test_a_refused_renewal_shows_as_not_connected_and_what_waits_is_tried_again(): void
    {
        $plugin = $this->harness->connected();
        $this->harness->quickBooks->refuseRenewal = true;

        $renewed = $plugin->renewConnection();
        $this->harness->clock->advance(3600);
        $posted = $plugin->post($this->payment('payment:refused', 'PostingRefused000000001'));

        $this->assertInstanceOf(Refusal::class, $renewed);
        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame(RefusalCode::Unavailable, $posted->code);
        $this->assertFalse($plugin->connected(), 'The page offers Connect again.');
        $this->assertSame(['Connection refused'], array_values(array_filter(array_map(static fn (PluginProblem $problem): string => $problem->title, $plugin->problems()), static fn (string $title): bool => $title === 'Connection refused')));
    }

    /**
     * A payment by check is a sales receipt to the payer s customer in its account with its item lines.
     */
    public function test_a_payment_by_check_is_a_sales_receipt_to_the_payer_s_customer_in_its_account_with_its_item_lines(): void
    {
        $posted = $this->exporter()->post($this->payment('payment:check-one', 'PostingCheck0000000001', [new AccountingLine('Membership', 4500, 'Membership, November'), new AccountingLine('State sales tax', 315, 'Tax', 'State sales tax')]));

        $this->assertInstanceOf(AccountingPosted::class, $posted);
        $this->assertSame('SalesReceipt', $posted->externalType);
        $receipt = $this->harness->quickBooks->of('SalesReceipt')[$posted->externalId];
        $this->assertSame(['36', '5', '1042'], [$receipt['DepositToAccountRef']['value'], $receipt['PaymentMethodRef']['value'], $receipt['PaymentRefNum']]);
        $this->assertSame([['1', '45.00'], ['3', '3.15']], array_map(static fn (array $line): array => [$line['SalesItemLineDetail']['ItemRef']['value'], $line['Amount']], $receipt['Line']));
        $this->assertSame(QuickBooksPostings::docNumber($this->payment('payment:check-one', 'x')), $receipt['DocNumber']);
        $this->assertStringContainsString('payment:check-one', (string) $receipt['PrivateNote']);
        $customer = $this->harness->quickBooks->of('Customer')[$receipt['CustomerRef']['value']];
        $this->assertSame(['Ada Lovelace (MH AbCdEfGhIjKlMnOpQrStUv)', 'ada@example.org'], [$customer['DisplayName'], $customer['PrimaryEmailAddr']['Address']]);
        $this->assertSame([AccountingPayeeType::Customer, $customer['Id']], [$posted->payees[0]->type, $posted->payees[0]->reference], 'The customer made is answered, to be kept on the person.');
        $this->assertStringContainsString('"Amount":45.00', $this->harness->quickBooks->lastRequest()->body(), 'An amount is sent as a number, from its minor units, never a float.');
    }

    /**
     * A customer is found by this system s id of the person and none made twice.
     */
    public function test_a_customer_is_found_by_this_system_s_id_of_the_person_and_none_made_twice(): void
    {
        $plugin = $this->exporter();
        $plugin->post($this->payment('payment:first', 'PostingFirst0000000001'));
        $plugin->post($this->payment('payment:second', 'PostingSecond000000001'));

        $this->assertCount(1, $this->harness->quickBooks->of('Customer'));
    }

    /**
     * A payment company s sale goes to its clearing account.
     */
    public function test_a_payment_company_s_sale_goes_to_its_clearing_account(): void
    {
        $sale = new AccountingRecord(AccountingRecordType::Payment, 'payment:square-sale', 'PostingSquare000000001', '2026-11-02', 'USD', [new AccountingLine('Membership', 5000, 'Membership')], 'Payment', null, 'Square', 'sqPaymentId123');

        $posted = $this->exporter()->post($sale);

        $this->assertInstanceOf(AccountingPosted::class, $posted);
        $this->assertSame('37', $this->harness->quickBooks->of('SalesReceipt')[$posted->externalId]['DepositToAccountRef']['value']);
    }

    /**
     * A mapping unset waits for a person naming the setting.
     */
    public function test_a_mapping_unset_waits_for_a_person_naming_the_setting(): void
    {
        $plugin = $this->harness->connected(['lineItems' => ['Fee' => ['item' => ['id' => '2', 'name' => 'Fees']]]]);

        $posted = $plugin->post($this->payment('payment:unmapped', 'PostingUnmapped0000001'));

        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame(RefusalCode::NeedsPerson, $posted->code);
        $this->assertStringContainsString('lineItems', $posted->message);
        $this->assertSame([], $this->harness->quickBooks->bodiesTo('salesreceipt'), 'Nothing is made.');
    }

    /**
     * A reference quickbooks no longer holds waits for a person in quickbooks words.
     */
    public function test_a_reference_quickbooks_no_longer_holds_waits_for_a_person_in_quickbooks_words(): void
    {
        $plugin = $this->harness->connected(['paymentMethodAccounts' => ['check' => ['account' => ['id' => '999', 'name' => 'Closed account']]]]);

        $posted = $plugin->post($this->payment('payment:stale', 'PostingStale000000001'));

        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame(RefusalCode::NeedsPerson, $posted->code);
        $this->assertStringContainsString('Invalid Reference Id', $posted->message);
    }

    /**
     * Too many calls is tried again later.
     */
    public function test_too_many_calls_is_tried_again_later(): void
    {
        $plugin = $this->exporter();
        $this->harness->quickBooks->faults['salesreceipt'] = [429, '3001', 'message=ThrottleExceeded; errorCode=003001; statusCode=429'];

        $posted = $plugin->post($this->payment('payment:throttled', 'PostingThrottled000001'));

        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame(RefusalCode::Unavailable, $posted->code);
    }

    /**
     * A payment to a person is a purchase to a new 1099 vendor with its pay its reimbursement and receipts.
     */
    public function test_a_payment_to_a_person_is_a_purchase_to_a_new_1099_vendor_with_its_pay_its_reimbursement_and_receipts(): void
    {
        $record = new AccountingRecord(AccountingRecordType::InstructorPayment, 'instructorPayment:pay-one', 'PostingPaid0000000001', '2026-11-03', 'USD', [
            new AccountingLine(AccountingLine::PAY, 12000, 'Pay'),
            new AccountingLine(AccountingLine::REIMBURSEMENT, 2350, 'Plywood', null, new SettingChoice('63', 'Supplies')),
        ], 'Payment', 'check', null, null, '2201', new AccountingParty('ZyXwVuTsRqPoNmLkJiHgFe', 'Grace Hopper', 'grace@example.org'), receipts: [new AccountingReceipt('receipt-1.jpg', 'image/jpeg', "\xFF\xD8\xFFreceipt-bytes")]);

        $posted = $this->exporter()->post($record);

        $this->assertInstanceOf(AccountingPosted::class, $posted);
        $purchase = $this->harness->quickBooks->of('Purchase')[$posted->externalId];
        $this->assertSame(['Check', '35', 'Vendor'], [$purchase['PaymentType'], $purchase['AccountRef']['value'], $purchase['EntityRef']['type']]);
        $this->assertSame([['62', '120.00'], ['63', '23.50']], array_map(static fn (array $line): array => [$line['AccountBasedExpenseLineDetail']['AccountRef']['value'], $line['Amount']], $purchase['Line']), 'Pay on the pay account, the reimbursement on the account its approval named.');
        $vendor = $this->harness->quickBooks->of('Vendor')[$purchase['EntityRef']['value']];
        $this->assertSame(['Grace Hopper', true], [$vendor['DisplayName'], $vendor['Vendor1099']]);
        $this->assertSame([['Purchase', 'Receipt', QuickBooksPostings::docNumber($record).'-receipt-1.jpg', 'image/jpeg']], array_map(static fn (array $upload): array => [$upload['entity'], $upload['metadata']['Category'], $upload['name'], $upload['type']], $this->harness->quickBooks->uploads));
    }

    /**
     * A vendor of the name is never matched by itself.
     */
    public function test_a_vendor_of_the_name_is_never_matched_by_itself(): void
    {
        $plugin = $this->exporter();
        $plugin->post($this->payment('payment:customer', 'PostingCustomer000001'));
        $this->harness->quickBooks->objects['Vendor']['900'] = ['Id' => '900', 'DisplayName' => 'Grace Hopper', 'SyncToken' => '0'];
        $record = new AccountingRecord(AccountingRecordType::InstructorPayment, 'instructorPayment:named', 'PostingNamed00000000001', '2026-11-03', 'USD', [new AccountingLine(AccountingLine::PAY, 5000, 'Pay')], 'Payment', 'cash', party: new AccountingParty('ZyXwVuTsRqPoNmLkJiHgFe', 'Grace Hopper', null));

        $refused = $plugin->post($record);
        $picked = $plugin->post(new AccountingRecord(AccountingRecordType::InstructorPayment, 'instructorPayment:named', 'PostingNamed00000000001', '2026-11-03', 'USD', [new AccountingLine(AccountingLine::PAY, 5000, 'Pay')], 'Payment', 'cash', party: new AccountingParty('ZyXwVuTsRqPoNmLkJiHgFe', 'Grace Hopper', null, ['vendor' => '900'])));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NeedsPerson, $refused->code);
        $this->assertInstanceOf(AccountingPosted::class, $picked);
        $this->assertSame('900', $this->harness->quickBooks->of('Purchase')[$picked->externalId]['EntityRef']['value'], 'The vendor the treasurer picked is used.');
    }

    /**
     * A reimbursement given as credit is a balanced journal entry of the expense against the credit liability.
     */
    public function test_a_reimbursement_given_as_credit_is_a_balanced_journal_entry_of_the_expense_against_the_credit_liability(): void
    {
        $record = new AccountingRecord(AccountingRecordType::ReimbursementCredit, 'reimbursementCredit:one', 'PostingCredit00000000001', '2026-11-04', 'USD', [new AccountingLine(AccountingLine::REIMBURSEMENT, 1800, 'Filament', null, null)], 'Reimbursement', party: new AccountingParty('AbCdEfGhIjKlMnOpQrStUv', 'Ada Lovelace', null));

        $posted = $this->exporter()->post($record);

        $this->assertInstanceOf(AccountingPosted::class, $posted);
        $entry = $this->harness->quickBooks->of('JournalEntry')[$posted->externalId];
        $this->assertSame([['Debit', '64', '18.00'], ['Credit', '70', '18.00']], array_map(static fn (array $line): array => [$line['JournalEntryLineDetail']['PostingType'], $line['JournalEntryLineDetail']['AccountRef']['value'], $line['Amount']], $entry['Line']));
    }

    /**
     * A payout posts its fees and disputes then one transfer of its net and a second try finds the transfer.
     */
    public function test_a_payout_posts_its_fees_and_disputes_then_one_transfer_of_its_net_and_a_second_try_finds_the_transfer(): void
    {
        $plugin = $this->exporter();
        $payout = $this->payout(9_041, [new AccountingPayoutItem(PaymentSettlementItemType::Payment, 'pay-1', 10_000, 309, 'sr-1'), new AccountingPayoutItem(PaymentSettlementItemType::Dispute, 'dispute-1', -500, 0), new AccountingPayoutItem(PaymentSettlementItemType::Fee, 'fee-1', -150, 0)]);

        $first = $plugin->post($payout);
        $second = $plugin->post($payout);

        $this->assertInstanceOf(AccountingPosted::class, $first);
        $this->assertInstanceOf(AccountingPosted::class, $second);
        $this->assertSame(['Transfer', $first->externalId], [$second->externalType, $second->externalId]);
        $transfers = $this->harness->quickBooks->of('Transfer');
        $this->assertCount(1, $transfers);
        $this->assertSame(['37', '35', '90.41'], [$transfers[$first->externalId]['FromAccountRef']['value'], $transfers[$first->externalId]['ToAccountRef']['value'], $transfers[$first->externalId]['Amount']]);
        $entries = array_values($this->harness->quickBooks->of('JournalEntry'));
        $this->assertCount(1, $entries, 'The fees and disputes are posted once.');
        $this->assertSame([['Debit', '60', '3.09'], ['Debit', '61', '5.00'], ['Debit', '60', '1.50'], ['Credit', '37', '9.59']], array_map(static fn (array $line): array => [$line['JournalEntryLineDetail']['PostingType'], $line['JournalEntryLineDetail']['AccountRef']['value'], $line['Amount']], $entries[0]['Line']));
    }

    /**
     * A payout below nothing is a transfer from the bank to the clearing account.
     */
    public function test_a_payout_below_nothing_is_a_transfer_from_the_bank_to_the_clearing_account(): void
    {
        $posted = $this->exporter()->post($this->payout(-3_000, [new AccountingPayoutItem(PaymentSettlementItemType::Refund, 're-1', -3_000, 0, 'rr-1')]));

        $this->assertInstanceOf(AccountingPosted::class, $posted);
        $transfer = $this->harness->quickBooks->of('Transfer')[$posted->externalId];
        $this->assertSame(['35', '37', '30.00'], [$transfer['FromAccountRef']['value'], $transfer['ToAccountRef']['value'], $transfer['Amount']]);
    }

    /**
     * A void of a sales receipt voids it and of a purchase deletes it.
     */
    public function test_a_void_of_a_sales_receipt_voids_it_and_of_a_purchase_deletes_it(): void
    {
        $plugin = $this->exporter();
        $receipt = $plugin->post($this->payment('payment:to-void', 'PostingToVoid000000001'));
        $this->assertInstanceOf(AccountingPosted::class, $receipt);

        $plugin->post(new AccountingRecord(AccountingRecordType::InstructorPaymentVoid, 'instructorPaymentVoid:one', 'PostingVoidOne000000001', '2026-11-05', 'USD', [], 'Void', voids: new AccountingVoided('SalesReceipt', $receipt->externalId)));

        $this->assertStringContainsString('operation=void', $this->harness->quickBooks->lastRequest()->url());
        $this->assertFalse($plugin->stillThere(new AccountingVoided('SalesReceipt', $receipt->externalId)));
    }

    /**
     * No address no tax id and no secret leaves for quickbooks.
     */
    public function test_no_address_no_tax_id_and_no_secret_leaves_for_quickbooks(): void
    {
        $plugin = $this->exporter();
        $plugin->post($this->payment('payment:private', 'PostingPrivate000000001'));

        foreach ($this->harness->quickBooks->requests as $request) {
            $this->assertStringNotContainsString('BillAddr', $request->body());
            $this->assertStringNotContainsString('TaxIdentifier', $request->body());
            if ($request->url() !== QuickBooksApi::TOKENS) {
                $this->assertStringNotContainsString(RecordedQuickBooks::CLIENT_SECRET, $request->body());
            }
        }
        $this->assertNotSame([], $this->harness->quickBooks->bodiesTo('customer'), 'It looked where an address would be sent.');
        $this->assertStringNotContainsString('refresh-', json_encode($this->harness->log->entries(), JSON_THROW_ON_ERROR));
    }

    /**
     * A company s switch turned on is posted from the moment it is first seen and forgotten when off.
     */
    public function test_a_company_s_switch_turned_on_is_posted_from_the_moment_it_is_first_seen_and_forgotten_when_off(): void
    {
        $plugin = $this->harness->plugin();
        $first = $plugin->scope();
        $this->harness->clock->advance(600);
        $again = $plugin->scope();
        $off = $this->harness->plugin(['processors' => ['Square' => ['postSales' => false]]])->scope();

        $this->assertSame(['Square'], array_keys($first->postsSalesFrom));
        $this->assertEquals($first->postsSalesFrom['Square'], $again->postsSalesFrom['Square'], 'The moment is kept, not moved.');
        $this->assertSame([], $off->postsSalesFrom);
        $this->assertNull($this->harness->store->get('postSalesFrom.Square'));
    }

    /**
     * A list of choices is read from the company and searched.
     */
    public function test_a_list_of_choices_is_read_from_the_company_and_searched(): void
    {
        $choices = $this->exporter();
        $this->assertInstanceOf(QuickBooksPlugin::class, $choices);

        $found = $choices->choices('expenseAccounts', 'pay');

        $this->assertIsArray($found);
        $this->assertSame(['Instructor Pay'], array_map(static fn (SettingChoice $choice): string => $choice->name, $found));
    }

    /**
     * The feed of a company s own connection is read from its clearing account.
     */
    public function test_the_feed_of_a_company_s_own_connection_is_read_from_its_clearing_account(): void
    {
        $plugin = $this->exporter();
        $this->harness->quickBooks->objects['SalesReceipt']['500'] = ['Id' => '500', 'TxnDate' => '2026-11-02', 'DepositToAccountRef' => ['value' => '37'], 'TotalAmt' => '25.00', 'PaymentRefNum' => 'sqPayment500', 'CurrencyRef' => ['value' => 'USD']];
        $this->harness->quickBooks->objects['SalesReceipt']['501'] = ['Id' => '501', 'TxnDate' => '2026-11-02', 'DepositToAccountRef' => ['value' => '36'], 'TotalAmt' => '10.00', 'CurrencyRef' => ['value' => 'USD']];

        $feed = $plugin->feed('Square', '2026-11-01', '2026-11-30');

        $this->assertIsArray($feed);
        $this->assertSame([['500', 2500, 'sqPayment500']], array_map(static fn (AccountingFeedEntry $entry): array => [$entry->externalId, $entry->amount, $entry->companyReference], $feed));
    }

    /**
     * Post again carries a request id of its own, so an object deleted in the books is made again.
     */
    public function test_post_again_carries_a_request_id_of_its_own_so_a_deleted_object_is_made_again(): void
    {
        $plugin = $this->exporter();
        $record = $this->payment('payment:post-again', 'PostingPostAgain000001');
        $first = $plugin->post($record);
        $this->assertInstanceOf(AccountingPosted::class, $first);
        $this->harness->quickBooks->objects['SalesReceipt'][$first->externalId]['status'] = 'Deleted';

        $repeat = $plugin->post($record);
        $again = $plugin->post($record->withRequestId('NewAttempt000000000001'));

        $this->assertInstanceOf(AccountingPosted::class, $repeat);
        $this->assertSame($first->externalId, $repeat->externalId, 'A repeat of the same request id is answered the first object.');
        $this->assertInstanceOf(AccountingPosted::class, $again);
        $this->assertNotSame($first->externalId, $again->externalId, 'A new attempt makes the object again.');
    }

    /**
     * A lookup quickbooks refused is never taken as none, and nothing is made after it.
     */
    public function test_a_lookup_quickbooks_refused_is_never_taken_as_none_and_nothing_is_made(): void
    {
        $plugin = $this->exporter();
        $this->harness->quickBooks->faults['query'] = [500, '10000', 'An application error has occurred while processing your request'];

        $posted = $plugin->post(new AccountingRecord(AccountingRecordType::Payment, 'payment:lookup-fault', 'PostingLookupFault0001', '2026-11-02', 'USD', [new AccountingLine('Membership', 5000, 'Membership')], 'Payment', 'check', methodReference: '77'));

        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame(RefusalCode::Unavailable, $posted->code);
        $this->assertSame([], $this->harness->quickBooks->bodiesTo('salesreceipt'));
    }

    /**
     * A receipt a try failed to attach is attached by the next, and none twice.
     */
    public function test_a_receipt_a_try_failed_to_attach_is_attached_by_the_next_and_none_twice(): void
    {
        $plugin = $this->exporter();
        $record = new AccountingRecord(AccountingRecordType::InstructorPayment, 'instructorPayment:receipts', 'PostingReceipts0000001', '2026-11-03', 'USD', [new AccountingLine(AccountingLine::REIMBURSEMENT, 900, 'Glue')], 'Payment', 'cash', party: new AccountingParty('ReceiptPersonId0000001', 'Ruth Receipt', null), receipts: [new AccountingReceipt('receipt-1.png', 'image/png', "\x89PNGbytes"), new AccountingReceipt('receipt-2.png', 'image/png', "\x89PNGmore")]);
        $this->harness->quickBooks->faults['upload'] = [500, '10000', 'Upload failed'];

        $first = $plugin->post($record);
        $second = $plugin->post($record);
        $third = $plugin->post($record);

        $this->assertInstanceOf(Refusal::class, $first);
        $this->assertSame(RefusalCode::Unavailable, $first->code, 'A failed attachment is tried again, never left as posted.');
        $this->assertInstanceOf(AccountingPosted::class, $second);
        $this->assertInstanceOf(AccountingPosted::class, $third);
        $this->assertCount(1, $this->harness->quickBooks->of('Purchase'));
        $this->assertCount(2, $this->harness->quickBooks->uploads, 'Each picture is attached once.');
    }

    /**
     * A reimbursement given as credit carries its receipt pictures.
     */
    public function test_a_reimbursement_given_as_credit_carries_its_receipt_pictures(): void
    {
        $record = new AccountingRecord(AccountingRecordType::ReimbursementCredit, 'reimbursementCredit:pictures', 'PostingCreditPics00001', '2026-11-04', 'USD', [new AccountingLine(AccountingLine::REIMBURSEMENT, 1200, 'Tape')], 'Reimbursement', receipts: [new AccountingReceipt('receipt-1.jpg', 'image/jpeg', "\xFF\xD8\xFFtape")]);

        $posted = $this->exporter()->post($record);

        $this->assertInstanceOf(AccountingPosted::class, $posted);
        $this->assertSame([['JournalEntry', $posted->externalId]], array_map(static fn (array $upload): array => [$upload['entity'], (string) $upload['metadata']['AttachableRef'][0]['EntityRef']['value']], $this->harness->quickBooks->uploads));
    }

    /**
     * Not connected, a post waits and is tried again, never for a person.
     */
    public function test_not_connected_a_post_is_tried_again_never_left_for_a_person(): void
    {
        $posted = $this->harness->plugin()->post($this->payment('payment:unconnected', 'PostingUnconnected0001'));

        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame(RefusalCode::Unavailable, $posted->code);
    }

    /**
     * Another company than the first is refused, and the scope names the first.
     */
    public function test_another_company_than_the_first_is_refused_and_the_scope_names_the_first(): void
    {
        $plugin = $this->harness->connected();
        $plugin->disconnect();

        $refused = $plugin->finishConnection(new OAuthReturn('good-code', 'https://frontend.example/back', ['realmId' => '4620816365000000']));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertFalse($plugin->connected());
        $this->assertSame(RecordedQuickBooks::REALM, $plugin->scope()->company);
    }

    /**
     * Its facts name the company by its name and never by its id.
     */
    public function test_its_facts_name_the_company_by_its_name_and_never_by_its_id(): void
    {
        $facts = $this->harness->connected()->facts();

        $words = implode(' ', array_map(static fn (PluginFact $fact): string => $fact->label.' '.$fact->value, $facts));
        $this->assertStringContainsString('Connected to Sandbox Company_US_1', $words);
        $this->assertStringNotContainsString(RecordedQuickBooks::REALM, $words);
    }

    /**
     * A token quickbooks refuses marks the connection refused, posts nothing and asks nothing more.
     */
    public function test_a_token_quickbooks_refuses_marks_the_connection_refused_posts_nothing_and_asks_nothing_more(): void
    {
        $plugin = $this->harness->connected();
        $this->harness->store->putSecret(QuickBooksConnection::ACCESS, 'revoked-token');

        $posted = $plugin->post($this->payment('payment:token-refused', 'PostingTokenRefused001'));
        $asked = count($this->harness->quickBooks->requests);
        $again = $plugin->post($this->payment('payment:token-refused', 'PostingTokenRefused001'));

        $this->assertInstanceOf(Refusal::class, $posted);
        $this->assertSame(RefusalCode::Unavailable, $posted->code);
        $this->assertSame([], $this->harness->quickBooks->bodiesTo('salesreceipt'));
        $this->assertFalse($plugin->connected(), 'The core skips its runs until it is connected again.');
        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame($asked, count($this->harness->quickBooks->requests), 'Nothing more is asked.');
    }

    /**
     * A customer is made by each attempt's own request id, so a later attempt makes one afresh.
     */
    public function test_a_customer_is_made_by_each_attempt_s_own_request_id_so_a_later_attempt_makes_one_afresh(): void
    {
        $plugin = $this->exporter();
        $first = $plugin->post($this->payment('payment:customer-one', 'PostingCustomerOne0001'));
        $this->assertInstanceOf(AccountingPosted::class, $first);
        $customer = (string) $first->payees[0]->reference;
        $this->harness->quickBooks->objects['Customer'][$customer]['status'] = 'Deleted';

        $second = $plugin->post($this->payment('payment:customer-two', 'PostingCustomerTwo0001'));

        $this->assertInstanceOf(AccountingPosted::class, $second);
        $this->assertNotSame($customer, $second->payees[0]->reference, 'Not the first attempt\'s answer again.');
    }

    /**
     * Sandbox pending a transfer carries the payout s key where a query finds it.
     */
    public function test_sandbox_pending_a_transfer_carries_the_payout_s_key_where_a_query_finds_it(): void
    {
        $plugin = $this->exporter();
        $payout = $this->payout(1_000, [new AccountingPayoutItem(PaymentSettlementItemType::Payment, 'pay-9', 1_000, 0, 'sr-9')]);
        $plugin->post($payout);

        $transfer = array_values($this->harness->quickBooks->of('Transfer'))[0];
        $this->assertStringContainsString(QuickBooksPostings::docNumber($payout), (string) $transfer['PrivateNote']);
    }

    /**
     * Sandbox pending docnumber holds the short key within its length and a query finds it.
     */
    public function test_sandbox_pending_docnumber_holds_the_short_key_within_its_length_and_a_query_finds_it(): void
    {
        $record = $this->payment('payment:doc-number', 'PostingDocNumber000001');

        $key = QuickBooksPostings::docNumber($record);

        $this->assertLessThanOrEqual(QuickBooksPostings::DOC_NUMBER_LENGTH, strlen($key));
        $this->assertMatchesRegularExpression('/^MHP[0-9A-F]{17}$/', $key);
    }

    /**
     * Sandbox pending a repeat of a request id answers the first and makes nothing twice.
     */
    public function test_sandbox_pending_a_repeat_of_a_request_id_answers_the_first_and_makes_nothing_twice(): void
    {
        $plugin = $this->exporter();
        $record = $this->payment('payment:request-id', 'PostingRequestId000001');
        $plugin->post($record);
        $id = (string) array_key_last($this->harness->quickBooks->of('SalesReceipt'));
        $this->harness->quickBooks->objects['SalesReceipt'][$id]['DocNumber'] = 'typed-by-hand';

        $again = $plugin->post($record);

        $this->assertInstanceOf(AccountingPosted::class, $again);
        $this->assertSame($id, $again->externalId);
        $this->assertCount(1, $this->harness->quickBooks->of('SalesReceipt'));
    }

    /**
     * Sandbox pending deposit to account ref is sent on every receipt.
     */
    public function test_sandbox_pending_deposit_to_account_ref_is_sent_on_every_receipt(): void
    {
        $this->exporter()->post($this->payment('payment:deposit-to', 'PostingDepositTo000001'));

        foreach ($this->harness->quickBooks->bodiesTo('salesreceipt') as $body) {
            $this->assertArrayHasKey('DepositToAccountRef', $body);
        }
    }

    /**
     * Sandbox pending tax is sent as a line of its own item never left to automated sales tax.
     */
    public function test_sandbox_pending_tax_is_sent_as_a_line_of_its_own_item_never_left_to_automated_sales_tax(): void
    {
        $this->exporter()->post($this->payment('payment:tax-line', 'PostingTaxLine0000001', [new AccountingLine('Membership', 1000, 'Membership'), new AccountingLine('State sales tax', 70, 'Tax', 'State sales tax')]));

        $body = $this->harness->quickBooks->bodiesTo('salesreceipt')[0];
        $this->assertArrayNotHasKey('TxnTaxDetail', $body);
        $this->assertSame('3', $body['Line'][1]['SalesItemLineDetail']['ItemRef']['value']);
    }

    /**
     * Sandbox pending no negative deposit line is ever sent.
     */
    public function test_sandbox_pending_no_negative_deposit_line_is_ever_sent(): void
    {
        $this->exporter()->post($this->payout(-200, [new AccountingPayoutItem(PaymentSettlementItemType::Refund, 're-2', -200, 0, 'rr-2')]));

        $this->assertSame([], $this->harness->quickBooks->bodiesTo('deposit'), 'A payout is a transfer, never a deposit with a line below nothing.');
    }

    /**
     * A payment the plugin is mapped for.
     *
     * @param  string  $reference  Its reference.
     * @param  string  $postingId  The posting's id.
     * @param  ?list<AccountingLine>  $lines  Its lines; one of Membership where null.
     */
    #[\Override]
    protected function payment(string $reference, string $postingId, ?array $lines = null): AccountingRecord
    {
        return new AccountingRecord(AccountingRecordType::Payment, $reference, $postingId, '2026-11-02', 'USD', $lines ?? [new AccountingLine('Membership', 5000, 'Membership, November')], 'Payment', 'check', null, null, '1042', new AccountingParty('AbCdEfGhIjKlMnOpQrStUv', 'Ada Lovelace', 'ada@example.org'));
    }

    /**
     * A payout of Square's.
     *
     * @param  int  $net  What it paid out.
     * @param  list<AccountingPayoutItem>  $items  Its items.
     */
    private function payout(int $net, array $items): AccountingRecord
    {
        return new AccountingRecord(AccountingRecordType::Payout, 'payout:'.bin2hex(random_bytes(4)), 'PostingPayout'.bin2hex(random_bytes(4)).'x', '2026-11-06', 'USD', [], 'Payout', null, 'Square', 'po_'.bin2hex(random_bytes(4)), payoutItems: $items, payoutNet: $net);
    }
}
