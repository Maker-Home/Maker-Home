<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportKind;
use App\Enums\Integrations\ImportSourceAbility;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\WildApricotImportSource;
use Tests\Support\Integrations\Conformance\ImportSourceInterfaceConformance;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The mirror's source passes the `importSourceInterface` conformance suite against the account's API faked
 * in the shapes the account gives ({@see RecordedAccount}; docs/design.md INT-5, MIG-2): it reads a
 * contact as a person and the membership it holds as a membership by the field map, whether or not that
 * membership is switched on; it reads every invoice and payment from the account's paged lists, held to
 * the account's own counts, in outline or in full; it takes nothing of a card but four digits of the one
 * shape; and it reads nothing at all while the map is not set or cannot be read, nor without a key.
 */
final class WildApricotImportSourceTest extends ImportSourceInterfaceConformance
{
    /**
     * A field map of the shape the account's survey gave, with sample tender names.
     */
    public const string FIELD_MAP = <<<'JSON'
        {
          "people": {
            "name": ["FirstName", "LastName"],
            "email": "Email",
            "phone": "Phone",
            "householdRef": "Bundle ID",
            "householdPayer": {"from": "Member role", "equals": "Bundle Administrator"},
            "chatAccount": {"from": "slackid", "matches": "^U[A-Z0-9]{8,10}$"}
          },
          "memberships": {
            "planRef": "MembershipLevel.Id",
            "paidThrough": "Renewal due",
            "inForce": "MembershipEnabled",
            "memberSince": "Member since",
            "renewsAutomatically": {"from": "MemberRenewalType", "equals": "Automatic"},
            "standing": {"from": "Status", "values": {"Active": "good", "PendingRenewal": "grace", "Lapsed": "lapsed", "PendingNew": "pending", "PendingUpgrade": "good"}}
          },
          "invoices": {
            "personRef": "Contact.Id",
            "raisedOn": "DocumentDate",
            "paidAmount": "PaidAmount",
            "total": "Value",
            "invoiceKind": {"from": "OrderType", "values": {"MembershipRenewal": "renewal", "MembershipApplication": "joining", "MembershipLevelChange": "planChange", "EventRegistration": "checkout", "Undefined": "byHand"}}
          },
          "invoiceLines": {
            "words": "Notes",
            "amount": "Value",
            "kind": {"from": "OrderDetailType", "values": {"MemberLevel": "membershipTerm", "EventRegistration": "classSeat", "Unspecified": "fee"}}
          },
          "payments": {
            "personRef": "Contact.Id",
            "amount": "Value",
            "receivedOn": "DocumentDate",
            "paymentMethod": {"from": "Tender.Name", "values": {"Credit card": "plugin", "Recurring card payment": "plugin", "Cash": "cash", "Check": "check"}},
            "cardLastDigits": "PaymentMethodID",
            "note": "PublicComment",
            "refundedAmount": "RefundedAmount",
            "paymentKind": {"from": "Type", "values": {"DonationPayment": "donation"}}
          }
        }
        JSON;

    /** How many contacts the account holds, and how many of them carry a level. */
    private const int CONTACTS = 5;

    private const int WITH_A_LEVEL = 3;

    /** How many invoices and payments the account holds. */
    private const int INVOICES = 3;

    private const int PAYMENTS = 2;

    private RecordedAccount $account;

    private SteppingClock $clock;

    /**
     * The faked account, its clock and its pacing: two members, one contact whose membership is switched
     * off, and two that never had a level.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->account = new RecordedAccount;
        for ($id = 1; $id <= self::CONTACTS; $id++) {
            $this->account->hold(RecordedAccount::contact(100 + $id, "Name{$id}", $this->clock->now(), $id <= self::WITH_A_LEVEL ? 7 : null, $id <= self::WITH_A_LEVEL ? [
                'Member since' => RecordedAccount::memberSince($this->clock->now()->modify('-400 days')),
                'Renewal due' => RecordedAccount::renewalDue($this->clock->now()->modify($id === 3 ? '-60 days' : '+20 days')),
            ] : [], enabled: $id !== 3));
        }
        $date = $this->clock->now()->modify('-5 days')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= self::INVOICES; $id++) {
            $this->account->holdInvoice(500 + $id, 100 + $id, $date, [['Value' => 20.0, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Locker', 'Taxes' => null]]);
        }
        for ($id = 1; $id <= self::PAYMENTS; $id++) {
            $this->account->holdPayment(700 + $id, 100 + $id, $date, 20.0, 'Check', '', [500 + $id => 20.0]);
        }
    }

    /**
     * The source over the faked account, with its map and key set.
     */
    #[\Override]
    protected function source(): ImportSourceInterface
    {
        return $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP]);
    }

    /**
     * The abilities its manifest declares.
     *
     * @return list<ImportSourceAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'WildApricot');

        return array_values(array_filter($manifest->abilities, static fn (object $ability): bool => $ability instanceof ImportSourceAbility));
    }

    /**
     * How many records of a kind the account holds: every contact is a person, and every contact that
     * carries a level a membership, switched on or not.
     *
     * @param  ImportKind  $kind  The kind.
     */
    #[\Override]
    protected function heldOf(ImportKind $kind): int
    {
        return match ($kind) {
            ImportKind::People => self::CONTACTS,
            ImportKind::Invoices => self::INVOICES,
            ImportKind::Payments => self::PAYMENTS,
            default => self::WITH_A_LEVEL,
        };
    }

    /**
     * The recorded account answers in the shapes the account gives.
     */
    public function test_the_recorded_account_answers_in_the_shapes_the_account_gives(): void
    {
        $date = $this->clock->now()->modify('-3 days')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= 150; $id++) {
            $this->account->holdPayment(3000 + $id, 101, $date, 1.0, 'Check', '', []);
        }
        $this->account->voidInvoice(503, $date);
        $api = new AccountApi($this->account->http, $this->clock, new RecordedPause($this->clock));
        $this->assertIsInt($api->account(RecordedAccount::KEY));
        $get = function (string $path): array {
            $answer = $this->account->http->withToken('recorded-token-'.$this->account->tokensIssued)->get('https://api.wildapricot.org/v2.3/accounts/'.RecordedAccount::ACCOUNT_ID.$path)->json();
            $this->assertIsArray($answer);

            return $answer;
        };

        $this->assertCount(100, $get('/payments?idsOnly=true')['PaymentIdentifiers'], 'The list of payment ids is a hundred at a time.');
        $this->assertCount(52, $get('/payments?idsOnly=true&$skip=100')['PaymentIdentifiers']);
        $this->assertSame([501, 502], $this->sorted($get('/invoices?idsOnly=true&includeVoided=true')['InvoiceIdentifiers']), 'The list of invoice ids leaves voided ones out, even asked for them.');
        $this->assertSame(['Count' => 3], $get('/invoices?$count=true'), 'A count holds the voided ones whether asked for or not.');
        $invoices = $get('/invoices?includeVoided=true')['Invoices'];
        $this->assertCount(3, $invoices);
        foreach ($invoices as $invoice) {
            $this->assertArrayNotHasKey('OrderDetails', $invoice, 'The list carries no lines.');
        }
        $this->assertArrayHasKey('OrderDetails', $get('/invoices/501'));
        $payments = $get('/payments?$top=100')['Payments'];
        $this->assertSame(3150, $payments[0]['Id'], 'The list is newest first.');
        $this->assertArrayNotHasKey('DonationId', $payments[0]);
        $this->assertSame(['Donation', 'PaymentOrigin', 'PaymentProgress'], array_values(array_intersect(['Donation', 'PaymentOrigin', 'PaymentProgress'], array_keys($payments[0]))));
        $member = RecordedAccount::contact(1, 'Sample', $this->clock->now(), 7, [], enabled: false);
        $never = RecordedAccount::contact(2, 'Sample', $this->clock->now());
        $this->assertSame(['Active', false], [$member['Status'], $member['MembershipEnabled']], 'A membership switched off keeps its level and its status.');
        foreach (['MembershipLevel', 'Status', 'MembershipEnabled', 'MemberRenewalType'] as $property) {
            $this->assertArrayNotHasKey($property, $never);
        }
        $this->assertSame([], array_values(array_intersect(RecordedAccount::MEMBER_FIELDS, array_column($never['FieldValues'], 'FieldName'))), 'A contact that never had a level carries no field of a member.');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[-+]\d{2}:\d{2}$/', $member['ProfileLastUpdated']);
    }

    /**
     * A contact is read as a person and its membership as a membership by the map.
     */
    public function test_a_contact_is_read_as_a_person_and_its_membership_as_a_membership_by_the_map(): void
    {
        $this->account->hold(RecordedAccount::contact(901, 'Reed', $this->clock->now(), 9, [
            'Bundle ID' => 55,
            'Member role' => 'Bundle Administrator',
            'slackid' => 'U07QX4RT2L',
            'Member since' => RecordedAccount::memberSince($this->clock->now()->modify('-900 days')),
            'Renewal due' => RecordedAccount::renewalDue($this->clock->now()->modify('+27 days')),
        ], renewal: 'Automatic'));
        $source = $this->source();

        $counted = $source->read(new ImportRequest(ImportKind::People));
        $this->assertInstanceOf(ImportPage::class, $counted);
        $this->assertSame([], $counted->records, 'The first page checks the map and counts the contacts.');
        $ids = $source->read(new ImportRequest(ImportKind::People, $counted->nextCursor));
        $this->assertInstanceOf(ImportPage::class, $ids);
        $this->assertSame([], $ids->records, 'The next reads the ids alone.');
        $people = $source->read(new ImportRequest(ImportKind::People, $ids->nextCursor));
        $memberships = $this->readAll($source, ImportKind::Memberships);

        $this->assertInstanceOf(ImportPage::class, $people);
        $this->assertSame('901', $people->records[self::CONTACTS]->outsideId, 'The contacts are read in the order of their ids.');
        $this->assertSame([
            ImportFields::NAME => 'Reed Sample',
            ImportFields::EMAIL => 'contact-901@example.org',
            ImportFields::PHONE => null,
            ImportFields::HOUSEHOLD_REFERENCE => '55',
            ImportFields::HOUSEHOLD_PAYER => true,
            ImportFields::CHAT_ACCOUNT => 'U07QX4RT2L',
        ], $people->records[self::CONTACTS]->fields);
        $this->assertNotNull($people->records[self::CONTACTS]->changedAt);
        $this->assertNull($people->nextCursor, 'The page that reads the last id is the last.');
        $this->assertSame([
            ImportFields::PLAN_REFERENCE => '9',
            ImportFields::PAID_THROUGH => $this->clock->now()->modify('+27 days')->format('Y-m-d'),
            ImportFields::IN_FORCE => true,
            ImportFields::MEMBER_SINCE => $this->clock->now()->modify('-900 days')->format('Y-m-d'),
            ImportFields::RENEWS_AUTOMATICALLY => true,
            ImportFields::STANDING => 'good',
            ImportFields::PERSON_REFERENCE => '901',
        ], $this->recordOf($memberships, '901:9')->fields, 'The first day joined is memberSince, and no first day of a span is given.');
        $this->assertNull($this->recordOf($memberships, '901:9')->changedAt, 'A profile\'s last change says nothing of a membership.');
    }

    /**
     * A contact that never had a level is read as a person and gives no membership.
     */
    public function test_a_contact_that_never_had_a_level_is_read_as_a_person_and_gives_no_membership(): void
    {
        $people = $this->readAll($this->source(), ImportKind::People);
        $memberships = $this->readAll($this->source(), ImportKind::Memberships);

        $this->assertSame([
            ImportFields::NAME => 'Name4 Sample',
            ImportFields::EMAIL => 'contact-104@example.org',
            ImportFields::PHONE => null,
        ], $this->recordOf($people, '104')->fields, 'A field the contact does not carry is not given, and nothing stops the read.');
        $this->assertSame(['101:7', '102:7', '103:7'], array_map(static fn (ImportedRecord $record): string => $record->outsideId, $memberships));
    }

    /**
     * A membership switched off is given as not in force and its bundle as empty.
     */
    public function test_a_membership_switched_off_is_given_as_not_in_force_and_its_bundle_as_empty(): void
    {
        $this->account->hold(
            RecordedAccount::contact(910, 'Payer', $this->clock->now(), 8, ['Bundle ID' => 60, 'Member role' => 'Bundle Administrator'], enabled: false, status: 'Lapsed'),
            RecordedAccount::contact(911, 'Kept', $this->clock->now(), 8, ['Bundle ID' => 61, 'Member role' => 'Bundle member']),
        );

        $people = $this->readAll($this->source(), ImportKind::People);
        $memberships = $this->readAll($this->source(), ImportKind::Memberships);

        $this->assertFalse($this->recordOf($memberships, '910:8')->fields[ImportFields::IN_FORCE], 'A membership switched off still gives its record, so it is never read as gone.');
        $this->assertSame('lapsed', $this->recordOf($memberships, '910:8')->fields[ImportFields::STANDING]);
        $this->assertTrue($this->recordOf($memberships, '911:8')->fields[ImportFields::IN_FORCE]);
        $off = $this->recordOf($people, '910')->fields;
        $this->assertArrayHasKey(ImportFields::HOUSEHOLD_REFERENCE, $off);
        $this->assertNull($off[ImportFields::HOUSEHOLD_REFERENCE], 'Paid for by nobody, it is in no household.');
        $this->assertArrayNotHasKey(ImportFields::HOUSEHOLD_PAYER, $off);
        $this->assertSame(['61', false], [$this->recordOf($people, '911')->fields[ImportFields::HOUSEHOLD_REFERENCE], $this->recordOf($people, '911')->fields[ImportFields::HOUSEHOLD_PAYER]], 'Member role is plain text.');
    }

    /**
     * A chat account of another shape is not given.
     */
    public function test_a_chat_account_of_another_shape_is_not_given(): void
    {
        $this->account->hold(
            RecordedAccount::contact(920, 'Handle', $this->clock->now(), 7, ['slackid' => '@sample-handle']),
            RecordedAccount::contact(921, 'Long', $this->clock->now(), 7, ['slackid' => 'U07QX4RT2LMXXXX']),
            RecordedAccount::contact(922, 'Right', $this->clock->now(), 7, ['slackid' => 'U07QX4RT2']),
        );

        $people = $this->readAll($this->source(), ImportKind::People);

        $this->assertArrayNotHasKey(ImportFields::CHAT_ACCOUNT, $this->recordOf($people, '920')->fields, 'A handle is no id, and is not given at all.');
        $this->assertArrayNotHasKey(ImportFields::CHAT_ACCOUNT, $this->recordOf($people, '921')->fields, 'The whole value has the shape, or none is given.');
        $this->assertSame('U07QX4RT2', $this->recordOf($people, '922')->fields[ImportFields::CHAT_ACCOUNT] ?? null);
    }

    /**
     * An invoice is read by its id for its lines and a payment with what it pays.
     */
    public function test_an_invoice_is_read_by_its_id_for_its_lines_and_a_payment_with_what_it_pays(): void
    {
        $date = $this->clock->now()->modify('-2 days')->format('Y-m-d\T00:00:00');
        $this->account->holdInvoice(900, 101, $date, [
            ['Value' => 50.0, 'OrderDetailType' => 'MemberLevel', 'Notes' => 'Membership', 'Taxes' => ['Amount' => 53.75, 'CalculatedTax1' => 3.75, 'CalculatedTax2' => 0, 'NetAmount' => 50.0, 'RoundedAmount' => 53.75, 'Tax1' => ['Name' => 'Sales tax', 'PublicId' => 'T1', 'Rate' => 7.5], 'Tax2' => null]],
            ['Value' => -5.5, 'OrderDetailType' => 'Discount', 'Notes' => 'Early', 'Taxes' => null],
        ], 48.25);
        $this->account->holdPayment(901, 101, $date, 48.25, 'Credit card', 'Visa card ending with *4242', [900 => 48.25]);
        $this->account->holdPayment(902, 102, $date, 20.0, 'Check', '', [502 => 20.0], publicComment: 'Thank you');
        $this->account->refund(901, 5.0, $date);
        $source = $this->source();

        $invoices = $this->readAll($source, ImportKind::Invoices);
        $payments = $this->readAll($source, ImportKind::Payments);

        $this->assertSame([
            ImportFields::PERSON_REFERENCE => '101',
            ImportFields::RAISED_ON => $this->clock->now()->modify('-2 days')->format('Y-m-d'),
            ImportFields::PAID_AMOUNT => 4825,
            ImportFields::TOTAL => 4825,
            ImportFields::INVOICE_KIND => 'renewal',
            ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Membership',
            ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => 5000,
            ImportFields::lineField(0, ImportFields::LINE_KIND) => 'membershipTerm',
            ImportFields::taxField(0, 0, ImportFields::TAX_NAME) => 'Sales tax',
            ImportFields::taxField(0, 0, ImportFields::TAX_RATE) => 75000,
            ImportFields::taxField(0, 0, ImportFields::TAX_AMOUNT) => 375,
            ImportFields::lineField(1, ImportFields::LINE_WORDS) => 'Early',
            ImportFields::lineField(1, ImportFields::LINE_AMOUNT) => -550,
            ImportFields::lineField(1, ImportFields::LINE_KIND) => null,
        ], $this->recordOf($invoices, '900')->fields);
        $this->assertSame([
            ImportFields::PERSON_REFERENCE => '101',
            ImportFields::AMOUNT => 4825,
            ImportFields::RECEIVED_ON => $this->clock->now()->modify('-2 days')->format('Y-m-d'),
            ImportFields::PAYMENT_METHOD => 'plugin',
            ImportFields::REFUNDED_AMOUNT => 500,
            ImportFields::PAYMENT_KIND => null,
            ImportFields::CARD_LAST_DIGITS => '4242',
            ImportFields::paysField(0) => '900',
            ImportFields::paysAmountField(0) => 4825,
        ], $this->recordOf($payments, '901')->fields, 'The allocation to a refund pays no invoice; a note never written is not given.');
        $this->assertSame('Thank you', $this->recordOf($payments, '902')->fields[ImportFields::NOTE]);
        $byId = array_filter($this->account->requests(), static fn (Request $request): bool => preg_match('#/invoices/\d+$#', (string) parse_url($request->url(), PHP_URL_PATH)) === 1);
        $this->assertCount(self::INVOICES + 1, $byId, 'Each invoice is read by its id, since its list carries no lines.');
    }

    /**
     * Every payment is read past the first hundred and no list of ids is taken.
     */
    public function test_every_payment_is_read_past_the_first_hundred_and_no_list_of_ids_is_taken(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= 250; $id++) {
            $this->account->holdPayment(4000 + $id, 101, $date, 1.0, 'Check', '', []);
        }

        $whole = $this->readAll($this->source(), ImportKind::Payments);
        $outline = $this->readAll($this->source(), ImportKind::Payments, outline: true);

        $this->assertCount(250 + self::PAYMENTS, $whole);
        $this->assertCount(250 + self::PAYMENTS, $outline);
        $this->assertSame([], array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), 'idsOnly') && ! str_contains($request->url(), '/contacts'))), 'No list of the ids of documents is read.');
    }

    /**
     * A voided invoice is read from its list with the day it was voided.
     */
    public function test_a_voided_invoice_is_read_from_its_list_with_the_day_it_was_voided(): void
    {
        $this->account->voidInvoice(503, $this->clock->now()->format('Y-m-d\TH:i:s'));

        $invoices = $this->readAll($this->source(), ImportKind::Invoices);

        $this->assertSame($this->clock->now()->format('Y-m-d'), $this->recordOf($invoices, '503')->fields[ImportFields::VOIDED_ON]);
        $this->assertArrayNotHasKey(ImportFields::VOIDED_ON, $this->recordOf($invoices, '501')->fields);
        $this->assertCount(0, array_filter($this->account->requests(), static fn (Request $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/invoices/503')), 'A voided invoice needs no lines, and is not read by its id.');
    }

    /**
     * A card gives the four digits of the one shape and nothing else of its text goes anywhere.
     */
    public function test_a_card_gives_the_four_digits_of_the_one_shape_and_nothing_else_of_its_text_goes_anywhere(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        $shapes = [
            960 => ['Credit card', 'Visa card ending with *4242', '4242'],
            961 => ['Recurring card payment', 'Other Card ending with *1881', '1881'],
            962 => ['Credit card', 'MasterCard card ending with *5100', '5100'],
            963 => ['Credit card', '4242', null],
            964 => ['Credit card', 'Visa card ending with *42424', null],
            965 => ['Credit card', 'Card on file 7311 9902 4400', null],
            966 => ['Check', 'Visa card ending with *4242', null],
        ];
        foreach ($shapes as $id => [$tender, $text]) {
            $this->account->holdPayment($id, 101, $date, 10.0, $tender, $text, []);
        }
        $source = $this->source();

        $payments = $this->readAll($source, ImportKind::Payments);
        $outline = $this->readAll($source, ImportKind::Payments, outline: true);
        $mistyped = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace('"RefundedAmount"', '"RefundAmount"', self::FIELD_MAP)])->read(new ImportRequest(ImportKind::Payments));
        $this->assertInstanceOf(Refusal::class, $mistyped);

        foreach ($shapes as $id => [, , $digits]) {
            $this->assertSame($digits, $this->recordOf($payments, (string) $id)->fields[ImportFields::CARD_LAST_DIGITS] ?? null, "Payment {$id} gives its digits only from the one shape.");
            $this->assertSame(1000, $this->recordOf($payments, (string) $id)->fields[ImportFields::AMOUNT], 'The payment still comes.');
        }
        $elsewhere = [...$payments, ...$outline];
        foreach ($elsewhere as $index => $record) {
            if (isset($record->fields[ImportFields::CARD_LAST_DIGITS])) {
                $elsewhere[$index] = new ImportedRecord($record->kind, $record->outsideId, array_diff_key($record->fields, [ImportFields::CARD_LAST_DIGITS => true]), $record->changedAt);
            }
        }
        foreach (['Card on file 7311 9902 4400', '42424', 'card ending with'] as $text) {
            $this->assertFalse(self::holdsText($text, $payments, [$mistyped]), 'A method\'s text of another shape is in a record or a refusal.');
            $this->assertFalse(self::holdsText($text, $outline, []), 'A method\'s text of another shape is in an outline.');
        }
        foreach (['4242', '1881', '5100'] as $digits) {
            $this->assertFalse(self::holdsText($digits, $elsewhere, [$mistyped]), 'A card\'s digits are anywhere but its own field.');
        }
        $planted = [new ImportedRecord(ImportKind::Payments, '1', [ImportFields::NOTE => 'Card on file 7311 9902 4400'])];
        $this->assertTrue(self::holdsText('Card on file 7311 9902 4400', $planted, []), 'The search finds the text where it is put on purpose.');
        $this->assertTrue(self::holdsText('7311 9902', [], [new Refusal(RefusalCode::Unavailable, 'Read Card on file 7311 9902 4400.', '')]), 'And in a refusal\'s words.');
    }

    /**
     * A map that reads an admin's own note, or reads a card's text twice, is refused.
     */
    public function test_a_map_that_reads_an_admins_own_note_or_reads_a_cards_text_twice_is_refused(): void
    {
        $refused = [
            ['"PublicComment"', '"Comment"', 'Comment'],
            ['"total": "Value"', '"total": "Memo"', 'Memo'],
            ['"phone": "Phone"', '"phone": "Notes"', 'Notes'],
            ['"phone": "Phone"', '"phone": "Note"', 'Note'],
            ['"note": "PublicComment"', '"note": "PaymentMethodID"', 'card'],
            ['"cardLastDigits": "PaymentMethodID"', '"cardLastDigits": {"from": "PaymentMethodID", "matches": "\\\\d{4}"}', 'one place'],
        ];
        foreach ($refused as [$from, $to, $named]) {
            $page = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace($from, $to, self::FIELD_MAP)])->read(new ImportRequest(ImportKind::People));

            $this->assertInstanceOf(Refusal::class, $page, $to);
            $this->assertStringContainsString($named, $page->message);
        }
        $this->assertSame([], $this->account->requests(), 'A map refused for what it is reads nothing.');

        $bySystemCode = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace('"phone": "Phone"', '"phone": "'.RecordedAccount::FIELDS['Note'].'"', self::FIELD_MAP)]);
        $page = $bySystemCode->read(new ImportRequest(ImportKind::People));
        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertStringContainsString('admin\'s own note', $page->message, 'A note named by its system code is found from the account\'s fields.');
        $this->assertFalse($bySystemCode->selfTest()->passed);
    }

    /**
     * An outline gives each document as its list shows it at no call for each.
     */
    public function test_an_outline_gives_each_document_as_its_list_shows_it_at_no_call_for_each(): void
    {
        $this->account->voidInvoice(503, $this->clock->now()->format('Y-m-d\TH:i:s'));
        $source = $this->source();

        $invoices = $this->readAll($source, ImportKind::Invoices, outline: true);
        $payments = $this->readAll($source, ImportKind::Payments, outline: true);

        $this->assertSame([
            ImportFields::PERSON_REFERENCE => '101',
            ImportFields::RAISED_ON => $this->clock->now()->modify('-5 days')->format('Y-m-d'),
            ImportFields::PAID_AMOUNT => 0,
            ImportFields::TOTAL => 2000,
            ImportFields::INVOICE_KIND => 'renewal',
        ], $this->recordOf($invoices, '501')->fields, 'An outline carries no lines.');
        $this->assertSame($this->clock->now()->format('Y-m-d'), $this->recordOf($invoices, '503')->fields[ImportFields::VOIDED_ON]);
        $this->assertArrayNotHasKey(ImportFields::paysField(0), $this->recordOf($payments, '701')->fields, 'Nor anything of what a payment pays.');
        $this->assertNotNull($this->recordOf($payments, '701')->changedAt);
        $detail = array_filter($this->account->requests(), static fn (Request $request): bool => preg_match('#/(invoices/\d+|paymentAllocations)$#', (string) parse_url($request->url(), PHP_URL_PATH)) === 1);
        $this->assertSame([], array_values($detail), 'Nothing is read for each document.');
    }

    /**
     * A document's moment is read in the account's own time zone.
     */
    public function test_a_documents_moment_is_read_in_the_accounts_own_time_zone(): void
    {
        $this->account->touchPayment(701, '2030-01-15T10:30:00');

        $payments = $this->readAll($this->source(), ImportKind::Payments, outline: true);

        $this->assertSame('2030-01-15T15:30:00+00:00', $this->recordOf($payments, '701')->changedAt?->setTimezone(new \DateTimeZone('UTC'))->format('c'), 'A moment with no offset is the account\'s own time.');
    }

    /**
     * The documents of named people are read whole by contact.
     */
    public function test_the_documents_of_named_people_are_read_whole_by_contact(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= 130; $id++) {
            $this->account->holdPayment(5000 + $id, 102, $date, 2.0, 'Check', '', [502 => 2.0]);
        }
        $this->account->holdInvoice(950, 102, $date, [['Value' => 9.0, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Fee', 'Taxes' => null]]);
        $this->account->voidInvoice(950, $date);
        $source = $this->source();

        $invoices = $this->readAll($source, ImportKind::Invoices, onlyPeople: ['102', '104']);
        $payments = $this->readAll($source, ImportKind::Payments, onlyPeople: ['102', '104']);

        $this->assertSame(['502', '950'], $this->sorted(array_map(static fn (ImportedRecord $record): string => $record->outsideId, $invoices)));
        $this->assertCount(131, $payments, 'Every payment of the person, past the list\'s first page.');
        $this->assertSame('502', $this->recordOf($payments, '5130')->fields[ImportFields::paysField(0)]);
        $lists = array_filter($this->account->requests(), static fn (Request $request): bool => preg_match('#/(invoices|payments)$#', (string) parse_url($request->url(), PHP_URL_PATH)) === 1);
        foreach ($lists as $request) {
            $this->assertMatchesRegularExpression('/contactId=10[24]/', $request->url(), 'Each list is the person\'s own.');
        }
    }

    /**
     * A list that changes while it is read is read again and one never whole is refused.
     */
    public function test_a_list_that_changes_while_it_is_read_is_read_again_and_one_never_whole_is_refused(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= 150; $id++) {
            $this->account->holdPayment(6000 + $id, 101, $date, 1.0, 'Check', '', []);
        }
        $added = 0;
        $this->account->beforeAnswer = function (Request $request) use (&$added): void {
            if ($added === 0 && preg_match('/skip=100(&|$)/', $request->url()) === 1) {
                // A payment added between two pages pushes one already read onto the next page.
                $this->account->holdPayment(7001, 101, $this->clock->now()->format('Y-m-d\T00:00:00'), 1.0, 'Check', '', []);
                $added++;
            }
        };

        $payments = $this->readAll($this->source(), ImportKind::Payments, outline: true);

        $this->assertCount(150 + self::PAYMENTS + 1, array_unique(array_map(static fn (ImportedRecord $record): string => $record->outsideId, $payments)), 'The list read again holds the one added.');
        $counts = array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), 'count=true'));
        $this->assertCount(3, $counts, 'Counted before, after, and after the second read.');

        $this->account->beforeAnswer = function (Request $request): void {
            if (str_contains($request->url(), 'count=true')) {
                // An account that gains a payment between every count can never be shown whole.
                $this->account->holdPayment(8000 + count($this->account->requests()), 101, $this->clock->now()->format('Y-m-d\T00:00:00'), 1.0, 'Check', '', []);
            }
        };
        $source = $this->source();
        $cursor = null;
        $refused = null;
        for ($page = 0; $page < 100 && $refused === null; $page++) {
            $read = $source->read(new ImportRequest(ImportKind::Payments, $cursor, outline: true));
            if ($read instanceof Refusal) {
                $refused = $read;
            } else {
                $cursor = $read->nextCursor;
                $this->assertNotNull($cursor, 'A list never whole is never given as read to its end.');
            }
        }
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertStringContainsString('could not be shown whole', $refused->message);
    }

    /**
     * The contact ids are held to the account's count.
     */
    public function test_the_contact_ids_are_held_to_the_accounts_count(): void
    {
        $this->account->beforeAnswer = function (Request $request): void {
            if (str_contains($request->url(), 'idsOnly=true')) {
                // A contact added between every count and its list of ids.
                $this->account->hold(RecordedAccount::contact(2000 + count($this->account->requests()), 'Added', $this->clock->now()));
            }
        };
        $source = $this->source();
        $cursor = null;
        $answers = [];
        for ($page = 0; $page < 10; $page++) {
            $read = $source->read(new ImportRequest(ImportKind::People, $cursor));
            $answers[] = $read;
            if ($read instanceof Refusal) {
                break;
            }
            $cursor = $read->nextCursor;
        }

        $refused = end($answers);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('list of contacts could not be shown whole', $refused->message);
        $this->assertCount(2 * WildApricotImportSource::READS_OF_A_LIST, $answers, 'The ids are read three times, each on the page after a count, before the list is refused.');
    }

    /**
     * No page makes more than its calls whatever it reads.
     */
    public function test_no_page_makes_more_than_its_calls_whatever_it_reads(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= 45; $id++) {
            $this->account->holdPayment(2000 + $id, 101, $date, 1.0, 'Check', '', [501 => 1.0]);
            $this->account->holdInvoice(2500 + $id, 101, $date, [['Value' => 1.0, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Fee', 'Taxes' => null]]);
        }
        foreach ([[ImportKind::Payments, null], [ImportKind::Invoices, null], [ImportKind::Payments, ['101', '102']], [ImportKind::Invoices, ['101']]] as [$kind, $people]) {
            $source = $this->source();
            $records = [];
            $cursor = null;
            do {
                $before = count(array_filter($this->account->requests(), static fn (Request $request): bool => $request->url() !== AccountApi::TOKEN_ADDRESS));
                $page = $source->read(new ImportRequest($kind, $cursor, onlyPeople: $people));
                $this->assertInstanceOf(ImportPage::class, $page);
                $after = count(array_filter($this->account->requests(), static fn (Request $request): bool => $request->url() !== AccountApi::TOKEN_ADDRESS));
                $this->assertLessThanOrEqual(WildApricotImportSource::CALLS_PER_PAGE, $after - $before, 'Besides a token, a page makes at most twenty calls.');
                $records = [...$records, ...$page->records];
                $cursor = $page->nextCursor;
            } while ($cursor !== null);

            $this->assertNotSame([], $records);
        }
        $this->assertSame(20, WildApricotImportSource::CALLS_PER_PAGE);
    }

    /**
     * A run with nothing new reads the contacts and the outlines alone.
     */
    public function test_a_run_with_nothing_new_reads_the_contacts_and_the_outlines_alone(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= 245; $id++) {
            $this->account->hold(RecordedAccount::contact(10_000 + $id, "Bulk{$id}", $this->clock->now(), 7));
            $this->account->holdInvoice(20_000 + $id, 10_000 + $id, $date, [['Value' => 1.0, 'OrderDetailType' => 'MemberLevel', 'Notes' => 'Term', 'Taxes' => null]]);
            $this->account->holdPayment(30_000 + $id, 10_000 + $id, $date, 1.0, 'Check', '', [20_000 + $id => 1.0]);
        }
        $source = $this->source();

        $this->readAll($source, ImportKind::People);
        $this->readAll($source, ImportKind::Memberships);
        $this->readAll($source, ImportKind::Invoices, outline: true);
        $this->readAll($source, ImportKind::Payments, outline: true);

        $calls = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => $request->url() !== AccountApi::TOKEN_ADDRESS));
        // Each kind of contacts: the fields, the count, the ids, three pages of 100; each outline: the time zone, two counts, three pages of 100.
        $this->assertCount(2 * (3 + 3) + 2 * (3 + 3), $calls);
    }

    /**
     * A refresh reads the money of the contacts it names and skips what is gone.
     */
    public function test_a_refresh_reads_the_money_of_the_contacts_it_names_and_skips_what_is_gone(): void
    {
        $this->account->beforeAnswer = function (Request $request): void {
            if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/invoices/502')) {
                // Removed between its list and its read by id.
                $this->account->removeInvoice(502);
            }
        };
        $source = $this->source();

        $first = $source->read(new ImportRequest(ImportKind::Invoices, null, null, 100, ['102']));

        $this->assertInstanceOf(ImportPage::class, $first);
        $this->assertSame([], $first->records, 'The one invoice of the contact was removed before it was read, and the list counted again holds none.');
        $this->assertNull($first->nextCursor);
        $listed = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), '/invoices?')));
        $this->assertNotSame([], $listed);
        foreach ($listed as $request) {
            $this->assertStringContainsString('contactId=102', $request->url());
        }
        $payments = $source->read(new ImportRequest(ImportKind::Payments, null, null, 1, ['102']));
        $this->assertInstanceOf(ImportPage::class, $payments);
        $this->assertInstanceOf(Refusal::class, $source->read(new ImportRequest(ImportKind::Invoices, (string) $payments->nextCursor)), 'A cursor of payments is no cursor of invoices.');
    }

    /**
     * A map without money reads none and a mistyped property stops the read.
     */
    public function test_a_map_without_money_reads_none_and_a_mistyped_property_stops_the_read(): void
    {
        $withoutMoney = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::peopleOnlyMap()]);
        $page = $withoutMoney->read(new ImportRequest(ImportKind::Payments));
        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame([[], null], [$page->records, $page->nextCursor]);
        $this->assertSame([], $this->account->requests());

        $mistyped = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace('"PaidAmount"', '"PayedAmount"', self::FIELD_MAP)]);
        $refused = $mistyped->read(new ImportRequest(ImportKind::Invoices));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('PayedAmount', $refused->message);
        $this->assertFalse($mistyped->selfTest()->passed);
    }

    /**
     * A contact added or removed during a read shifts no other.
     */
    public function test_a_contact_added_or_removed_during_a_read_shifts_no_other(): void
    {
        $source = $this->source();
        $read = [];

        $page = $source->read(new ImportRequest(ImportKind::People, null, null, 2));
        $this->assertInstanceOf(ImportPage::class, $page);
        $page = $source->read(new ImportRequest(ImportKind::People, $page->nextCursor, null, 2));
        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame([], $page->records, 'The first pages are the count and the ids alone.');
        $page = $source->read(new ImportRequest(ImportKind::People, $page->nextCursor, null, 2));
        $this->assertInstanceOf(ImportPage::class, $page);
        $read = [...$read, ...array_map(static fn (ImportedRecord $record): string => $record->outsideId, $page->records)];
        $this->account->remove(101);
        $this->account->remove(104);
        $this->account->hold(RecordedAccount::contact(3, 'Early', $this->clock->now()));
        while ($page->nextCursor !== null) {
            $page = $source->read(new ImportRequest(ImportKind::People, $page->nextCursor, null, 2));
            $this->assertInstanceOf(ImportPage::class, $page);
            $read = [...$read, ...array_map(static fn (ImportedRecord $record): string => $record->outsideId, $page->records)];
        }

        $this->assertSame(['101', '102', '103', '105'], $read, 'Removing a contact already read skips none after it; one removed before its page is not answered; one added is not read.');
        $this->assertCount(1, array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), 'idsOnly=true')), 'The ids are read once, at the start.');
    }

    /**
     * Nothing is read while the field map is not set or cannot be read.
     */
    public function test_nothing_is_read_while_the_field_map_is_not_set_or_cannot_be_read(): void
    {
        $maps = [null, '', '{"people": {"email": "Email"}}', 'not json', '{"people": {"name": "FirstName", "favouriteColour": "Colour"}}'];

        foreach ($maps as $map) {
            $settings = ['apiKey' => RecordedAccount::KEY];
            if ($map !== null) {
                $settings['fieldMap'] = $map;
            }
            foreach ([ImportKind::People, ImportKind::Memberships] as $kind) {
                $page = $this->sourceWith($settings)->read(new ImportRequest($kind));

                $this->assertInstanceOf(Refusal::class, $page);
                $this->assertSame(RefusalCode::Unavailable, $page->code);
                $this->assertStringContainsString('field map', $page->message);
            }
        }
        $this->assertSame([], $this->account->requests(), 'Not a single call is made without a map.');
    }

    /**
     * Nothing is read without a key and its own test says so.
     */
    public function test_nothing_is_read_without_a_key_and_its_own_test_says_so(): void
    {
        $source = $this->sourceWith(['fieldMap' => self::FIELD_MAP]);

        $page = $source->read(new ImportRequest(ImportKind::People));
        $outcome = $source->selfTest();

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame('No API key is set, so nothing is read.', $page->message);
        $this->assertFalse($outcome->passed);
        $this->assertSame([], $this->account->requests());
    }

    /**
     * Its own test takes a token and names the account and the map.
     */
    public function test_its_own_test_takes_a_token_and_names_the_account_and_the_map(): void
    {
        $outcome = $this->sourceWith(['apiKey' => RecordedAccount::KEY])->selfTest();

        $this->assertTrue($outcome->passed);
        $this->assertStringContainsString('account '.RecordedAccount::ACCOUNT_ID, $outcome->detail);
        $this->assertStringContainsString('field map', $outcome->detail);
        $this->assertCount(1, $this->account->requests(), 'With no map, only the token is asked for.');
    }

    /**
     * A mistyped name in the map stops the read at its first page and its own test names it.
     */
    public function test_a_mistyped_name_in_the_map_stops_the_read_at_its_first_page_and_its_own_test_names_it(): void
    {
        $mistyped = str_replace('"Renewal due"', '"Renewal dew"', self::FIELD_MAP);
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => $mistyped]);

        $page = $source->read(new ImportRequest(ImportKind::Memberships));
        $outcome = $source->selfTest();

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Unavailable, $page->code);
        $this->assertStringContainsString('Renewal dew', $page->message);
        $this->assertFalse($outcome->passed);
        $this->assertStringContainsString('Renewal dew', $outcome->detail);
        $this->assertTrue($this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP])->selfTest()->passed, 'The map as surveyed passes.');
    }

    /**
     * A map that turns card payments into a way of paying the import does not hold, as one saved before
     * the rename of that way does, reads nothing at the start of a run, makes no call, and fails its own
     * test, naming the value.
     */
    public function test_a_map_value_the_import_does_not_hold_stops_a_run_before_any_call_and_fails_its_own_test(): void
    {
        $old = str_replace('"Credit card": "plugin"', '"Credit card": "card"', self::FIELD_MAP);
        $this->assertNotSame(self::FIELD_MAP, $old);
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => $old]);
        $why = 'The field map\'s payments turns Credit card into the paymentMethod card, which the import does not know: it knows plugin, cash, check, transfer.';

        foreach ([ImportKind::People, ImportKind::Memberships, ImportKind::Invoices, ImportKind::Payments] as $kind) {
            $page = $source->read(new ImportRequest($kind));

            $this->assertInstanceOf(Refusal::class, $page);
            $this->assertSame([RefusalCode::Unavailable, $why], [$page->code, $page->message]);
        }
        $this->assertSame([], $this->account->requests(), 'Not a single call is made.');
        $outcome = $source->selfTest();
        $this->assertFalse($outcome->passed);
        $this->assertStringContainsString($why, $outcome->detail);
    }

    /**
     * A refresh reads only the people it names.
     */
    public function test_a_refresh_reads_only_the_people_it_names(): void
    {
        $page = $this->source()->read(new ImportRequest(ImportKind::People, null, null, 100, ['102', '104']));

        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame(['102', '104'], array_map(static fn (ImportedRecord $record): string => $record->outsideId, $page->records));
        $this->assertNull($page->nextCursor);
        $this->assertCount(0, array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), 'idsOnly=true')));
    }

    /**
     * A kind it does not read or a moment to read changes since is refused.
     */
    public function test_a_kind_it_does_not_read_or_a_moment_to_read_changes_since_is_refused(): void
    {
        $kind = $this->source()->read(new ImportRequest(ImportKind::Events));
        $since = $this->source()->read(new ImportRequest(ImportKind::Payments, null, $this->clock->now()));
        $contacts = $this->source()->read(new ImportRequest(ImportKind::People, null, $this->clock->now()));

        foreach ([$kind, $since, $contacts] as $page) {
            $this->assertInstanceOf(Refusal::class, $page);
            $this->assertSame(RefusalCode::Malformed, $page->code);
        }
        $this->assertNotContains(ImportSourceAbility::ReadsChangesSince, $this->abilities(), 'It reads its lists whole and no longer says it reads what changed.');
        $this->assertContains(ImportSourceAbility::ReadsOutlines, $this->abilities());
    }

    /**
     * The map of the people and memberships alone.
     */
    public static function peopleOnlyMap(): string
    {
        $map = json_decode(self::FIELD_MAP, true, 8, JSON_THROW_ON_ERROR);
        unset($map['invoices'], $map['invoiceLines'], $map['payments']);

        return json_encode($map, JSON_THROW_ON_ERROR);
    }

    /**
     * Whether a text is anywhere in some records' ids and fields or in some refusals' words, searched
     * without ever putting the text into the test's output.
     *
     * @param  string  $text  The text.
     * @param  list<ImportedRecord>  $records  The records.
     * @param  list<ImportPage|Refusal>  $answers  Other answers, of which the refusals are searched.
     */
    private static function holdsText(string $text, array $records, array $answers): bool
    {
        foreach ($records as $record) {
            if (str_contains($record->outsideId, $text) || str_contains(json_encode($record->fields, JSON_THROW_ON_ERROR), $text)) {
                return true;
            }
        }
        foreach ($answers as $answer) {
            if ($answer instanceof Refusal && (str_contains($answer->message, $text) || str_contains($answer->devMessage, $text) || str_contains(json_encode($answer->fields, JSON_THROW_ON_ERROR), $text))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Some ids in order.
     *
     * @param  list<int|string>  $ids  The ids.
     * @return list<int|string>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /**
     * Every record of a kind, read to its end, in order.
     *
     * @param  ImportSourceInterface  $source  The source.
     * @param  ImportKind  $kind  The kind.
     * @param  bool  $outline  Whether invoices and payments are read in outline.
     * @param  ?list<string>  $onlyPeople  The only people whose records are read; null for every record.
     * @return list<ImportedRecord>
     */
    private function readAll(ImportSourceInterface $source, ImportKind $kind, bool $outline = false, ?array $onlyPeople = null): array
    {
        $records = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $source->read(new ImportRequest($kind, $cursor, null, 100, $cursor === null ? $onlyPeople : null, $outline));
            $this->assertInstanceOf(ImportPage::class, $page, $page instanceof Refusal ? $page->message.' '.$page->devMessage : '');
            foreach ($page->records as $record) {
                $records[] = $record;
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < 10_000);

        $unique = [];
        foreach ($records as $record) {
            $unique[$record->outsideId] ??= $record;
        }

        return array_values($unique);
    }

    /**
     * The one record read with a source's id.
     *
     * @param  list<ImportedRecord>  $records  The records read.
     * @param  string  $outsideId  The source's id.
     */
    private function recordOf(array $records, string $outsideId): ImportedRecord
    {
        $found = array_values(array_filter($records, static fn (ImportedRecord $record): bool => $record->outsideId === $outsideId));
        $this->assertCount(1, $found, "Record {$outsideId} is read once.");

        return $found[0];
    }

    /**
     * The source over the faked account, with some settings.
     *
     * @param  array<string, string|int|float|bool>  $settings  Its settings.
     */
    private function sourceWith(array $settings): WildApricotImportSource
    {
        return new WildApricotImportSource(
            new PluginContext('WildApricot', new PluginSettings($settings), new MemoryPluginStore),
            new AccountApi($this->account->http, $this->clock, new RecordedPause($this->clock)),
        );
    }
}
