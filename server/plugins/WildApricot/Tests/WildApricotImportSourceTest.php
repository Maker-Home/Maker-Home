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
 * The mirror's source passes the `importSourceInterface` conformance suite against the account's API faked from
 * the shapes its documentation gives (docs/design.md INT-5, MIG-2), reads a contact as a person and the
 * membership it holds as a membership by the field map, and reads nothing at all while the map is not
 * set or cannot be read, nor without a key.
 */
final class WildApricotImportSourceTest extends ImportSourceInterfaceConformance
{
    /** A field map of the shape a survey of an account's fields would give. */
    public const string FIELD_MAP = <<<'JSON'
        {
          "people": {
            "name": ["FirstName", "LastName"],
            "email": "Email",
            "dateOfBirth": "Birthday",
            "householdRef": "Bundle",
            "householdPayer": {"from": "Bundle role", "equals": "Administrator"},
            "chatAccount": "Chat account id"
          },
          "memberships": {
            "planRef": "MembershipLevel.Id",
            "startsOn": "Member since",
            "paidThrough": "Renewal due",
            "standing": {"from": "Status", "values": {"Active": "good", "Lapsed": "lapsed"}}
          },
          "invoices": {
            "personRef": "Contact.Id",
            "raisedOn": "DocumentDate",
            "paidAmount": "PaidAmount",
            "invoiceKind": {"from": "OrderType", "values": {"MembershipRenewal": "renewal"}}
          },
          "invoiceLines": {
            "words": "Notes",
            "amount": "Value",
            "kind": {"from": "OrderDetailType", "values": {"MemberLevel": "membershipTerm"}}
          },
          "payments": {
            "personRef": "Contact.Id",
            "amount": "Value",
            "receivedOn": "DocumentDate",
            "paymentMethod": {"from": "Tender.Name", "values": {"Credit card": "plugin", "Check": "check"}},
            "cardLastDigits": "PaymentMethodID",
            "note": "Comment",
            "paymentKind": {"from": "Type", "values": {"DonationPayment": "donation"}}
          }
        }
        JSON;

    /** How many contacts the account holds, and how many of them are members. */
    private const int CONTACTS = 5;

    private const int MEMBERS = 3;

    /** How many invoices and payments the account holds. */
    private const int INVOICES = 3;

    private const int PAYMENTS = 2;

    private RecordedAccount $account;

    private SteppingClock $clock;

    /**
     * The faked account, its clock and its pacing.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->account = new RecordedAccount;
        for ($id = 1; $id <= self::CONTACTS; $id++) {
            $this->account->hold(RecordedAccount::contact(100 + $id, "Name{$id}", $this->clock->now(), $id <= self::MEMBERS ? 7 : null, [
                'Member since' => $this->clock->now()->modify('-40 days')->format('Y-m-d\T00:00:00P'),
                'Renewal due' => $this->clock->now()->modify('+20 days')->format('Y-m-d\T00:00:00P'),
            ]));
        }
        $date = $this->clock->now()->modify('-5 days')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= self::INVOICES; $id++) {
            $this->account->holdInvoice(500 + $id, 100 + $id, $date, [['Value' => 20.0, 'OrderDetailType' => 'ExtraCost', 'Notes' => 'Locker', 'Taxes' => null]]);
        }
        for ($id = 1; $id <= self::PAYMENTS; $id++) {
            $this->account->holdPayment(700 + $id, 100 + $id, $date, 20.0, 'Check', '1001', [500 + $id => 20.0]);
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
        $abilities = array_values(array_filter($manifest->abilities, static fn (object $ability): bool => $ability instanceof ImportSourceAbility));

        return $abilities;
    }

    /**
     * How many records of a kind the account holds: every contact is a person, every member a membership.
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
            default => self::MEMBERS,
        };
    }

    /**
     * A contact is read as a person and its membership as a membership by the map.
     */
    public function test_a_contact_is_read_as_a_person_and_its_membership_as_a_membership_by_the_map(): void
    {
        $this->account->hold(RecordedAccount::contact(901, 'Reed', $this->clock->now(), 9, [
            'Birthday' => $this->clock->now()->modify('-12000 days')->format('Y-m-d\T00:00:00'),
            'Bundle' => 55,
            'Bundle role' => ['Id' => 2, 'Label' => 'Administrator'],
            'Chat account id' => 'U07QX4RT2LM',
            'Member since' => $this->clock->now()->modify('-3 days')->format('Y-m-d\T00:00:00P'),
            'Renewal due' => $this->clock->now()->modify('+27 days')->format('Y-m-d\T00:00:00P'),
        ]));
        $source = $this->source();

        $ids = $source->read(new ImportRequest(ImportKind::People));
        $this->assertInstanceOf(ImportPage::class, $ids);
        $this->assertSame([], $ids->records, 'The first read is the ids alone, so it makes one call to the list of contacts.');
        $this->assertNotNull($ids->nextCursor);
        $people = $source->read(new ImportRequest(ImportKind::People, $ids->nextCursor));
        $memberIds = $source->read(new ImportRequest(ImportKind::Memberships));
        $this->assertInstanceOf(ImportPage::class, $memberIds);
        $memberships = $source->read(new ImportRequest(ImportKind::Memberships, $memberIds->nextCursor));

        $this->assertInstanceOf(ImportPage::class, $people);
        $this->assertSame('901', $people->records[self::CONTACTS]->outsideId, 'The contacts are read in the order of their ids.');
        $this->assertSame([
            ImportFields::NAME => 'Reed Sample',
            ImportFields::EMAIL => 'contact-901@example.org',
            ImportFields::DATE_OF_BIRTH => $this->clock->now()->modify('-12000 days')->format('Y-m-d'),
            ImportFields::HOUSEHOLD_REFERENCE => '55',
            ImportFields::HOUSEHOLD_PAYER => true,
            ImportFields::CHAT_ACCOUNT => 'U07QX4RT2LM',
        ], $people->records[self::CONTACTS]->fields);
        $this->assertNotNull($people->records[self::CONTACTS]->changedAt);
        $this->assertNull($people->nextCursor, 'The page that reads the last id is the last.');
        $this->assertInstanceOf(ImportPage::class, $memberships);
        $this->assertSame([
            ImportFields::PLAN_REFERENCE => '9',
            ImportFields::STARTS_ON => $this->clock->now()->modify('-3 days')->format('Y-m-d'),
            ImportFields::PAID_THROUGH => $this->clock->now()->modify('+27 days')->format('Y-m-d'),
            ImportFields::STANDING => 'good',
            ImportFields::PERSON_REFERENCE => '901',
        ], $memberships->records[self::MEMBERS]->fields);
        $this->assertSame('901:9', $memberships->records[self::MEMBERS]->outsideId, 'A membership is the contact\'s on its level, so a change of level is a new record.');
    }

    /**
     * An invoice is read with its lines, the taxes on each and its amounts in minor units, and a payment
     * with the invoices it was allocated to; a card's last digits come with a payment by card alone, and a
     * check's number, which the account keeps in the same place, never does.
     */
    public function test_an_invoice_and_a_payment_are_read_by_the_map_in_minor_units(): void
    {
        $date = $this->clock->now()->modify('-2 days')->format('Y-m-d\T00:00:00');
        $this->account->holdInvoice(900, 101, $date, [
            ['Value' => 50.0, 'OrderDetailType' => 'MemberLevel', 'Notes' => 'Membership', 'Taxes' => ['Amount' => 53.75, 'CalculatedTax1' => 3.75, 'CalculatedTax2' => 0, 'NetAmount' => 50.0, 'RoundedAmount' => 53.75, 'Tax1' => ['Name' => 'Sales tax', 'PublicId' => 'T1', 'Rate' => 7.5], 'Tax2' => null]],
            ['Value' => -5.5, 'OrderDetailType' => 'Discount', 'Notes' => 'Early', 'Taxes' => null],
        ], 48.25);
        $this->account->holdPayment(901, 101, $date, 48.25, 'Credit card', '4242', [900 => 48.25]);
        $this->account->holdPayment(902, 102, $date, 20.0, 'Check', '100234', [502 => 20.0]);
        $source = $this->source();

        $invoices = $this->readAll($source, ImportKind::Invoices);
        $payments = $this->readAll($source, ImportKind::Payments);
        $invoice = $this->recordOf($invoices, '900');
        $byCard = $this->recordOf($payments, '901');
        $byCheck = $this->recordOf($payments, '902');

        $this->assertSame([
            ImportFields::PERSON_REFERENCE => '101',
            ImportFields::RAISED_ON => $this->clock->now()->modify('-2 days')->format('Y-m-d'),
            ImportFields::PAID_AMOUNT => 4825,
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
        ], $invoice->fields);
        $this->assertSame([
            ImportFields::PERSON_REFERENCE => '101',
            ImportFields::AMOUNT => 4825,
            ImportFields::RECEIVED_ON => $this->clock->now()->modify('-2 days')->format('Y-m-d'),
            ImportFields::PAYMENT_METHOD => 'plugin',
            ImportFields::CARD_LAST_DIGITS => '4242',
            ImportFields::NOTE => null,
            ImportFields::PAYMENT_KIND => null,
            ImportFields::paysField(0) => '900',
            ImportFields::paysAmountField(0) => 4825,
        ], $byCard->fields);
        $this->assertArrayNotHasKey(ImportFields::CARD_LAST_DIGITS, $byCheck->fields, 'A check\'s number is no card\'s digits.');
        $this->assertSame('check', $byCheck->fields[ImportFields::PAYMENT_METHOD]);
    }

    /**
     * A refresh reads the invoices and payments of the contacts it names alone, listed by contact, and
     * one the account no longer holds when its page comes is not answered.
     */
    public function test_a_refresh_reads_the_money_of_the_contacts_it_names_and_skips_what_is_gone(): void
    {
        $source = $this->source();

        $ids = $source->read(new ImportRequest(ImportKind::Invoices, null, null, 100, ['102']));
        $this->assertInstanceOf(ImportPage::class, $ids);
        $this->account->removeInvoice(502);
        $page = $source->read(new ImportRequest(ImportKind::Invoices, $ids->nextCursor));

        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame([], $page->records, 'The one invoice of the contact was removed before its page.');
        $this->assertNull($page->nextCursor);
        $listed = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), '/invoices?')));
        $this->assertCount(1, $listed);
        $this->assertStringContainsString('contactId=102', $listed[0]->url());
        $this->assertInstanceOf(Refusal::class, $source->read(new ImportRequest(ImportKind::Payments, (string) $ids->nextCursor)), 'A cursor of invoices is no cursor of payments.');
    }

    /**
     * A map that reads no money reads none and makes no call for it, and one that names a property an
     * invoice does not have stops the read and fails its own test.
     */
    public function test_a_map_without_money_reads_none_and_a_mistyped_property_stops_the_read(): void
    {
        $withoutMoney = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => WildApricotImportSourceTest::peopleOnlyMap()]);
        $page = $withoutMoney->read(new ImportRequest(ImportKind::Payments));
        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame([[], null], [$page->records, $page->nextCursor]);
        $this->assertSame([], $this->account->requests());

        $mistyped = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace('"PaidAmount"', '"PayedAmount"', self::FIELD_MAP)]);
        $ids = $mistyped->read(new ImportRequest(ImportKind::Invoices));
        $this->assertInstanceOf(ImportPage::class, $ids);
        $refused = $mistyped->read(new ImportRequest(ImportKind::Invoices, $ids->nextCursor));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('PayedAmount', $refused->message);
        $this->assertFalse($mistyped->selfTest()->passed);
    }

    /**
     * More invoices than the import ever read before it called a source endless are read whole, many to a
     * call from the account's list, each once.
     */
    public function test_more_invoices_than_the_old_page_cap_are_read_many_to_a_call(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        for ($id = 10_000; $id < 20_050; $id++) {
            $this->account->holdInvoice($id, 101, $date, [['Value' => 1.0, 'OrderDetailType' => 'ExtraCost', 'Notes' => 'Locker', 'Taxes' => null]]);
        }

        $invoices = $this->readAll($this->source(), ImportKind::Invoices);

        $this->assertCount(10_050 + self::INVOICES, $invoices);
        $this->assertCount(10_050 + self::INVOICES, array_unique(array_map(static fn (ImportedRecord $record): string => $record->outsideId, $invoices)), 'Each is read once.');
        $calls = array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), '/invoices'));
        $this->assertLessThanOrEqual(2 + intdiv(10_050 + self::INVOICES, AccountApi::DOCUMENT_PAGE_MAXIMUM), count($calls), 'One call for the ids, then a hundred to a call.');
    }

    /**
     * A page of payments makes at most twenty calls, however many of its payments carry allocations, and
     * the read goes on from where it stopped until every payment is read.
     */
    public function test_a_page_of_payments_keeps_its_calls_inside_the_limit_on_one_call(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= 45; $id++) {
            $this->account->holdPayment(2000 + $id, 101, $date, 1.0, 'Check', null, [501 => 1.0]);
        }
        $source = $this->source();
        $records = [];
        $cursor = null;
        do {
            $before = count($this->account->requests());
            $page = $source->read(new ImportRequest(ImportKind::Payments, $cursor));
            $this->assertInstanceOf(ImportPage::class, $page);
            $this->assertLessThanOrEqual(20, count($this->account->requests()) - $before - 1, 'Besides a token, a page makes at most twenty calls.');
            $records = [...$records, ...$page->records];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        $this->assertCount(45 + self::PAYMENTS, $records);
        $this->assertSame('501', $this->recordOf($records, '2045')->fields[ImportFields::paysField(0)]);
    }

    /**
     * Asked for what changed since a moment, it answers only the payments the account says changed since,
     * and reads the allocations of those alone; a voided invoice is read with the day it was voided.
     */
    public function test_only_what_changed_is_read_with_its_allocations_and_a_voided_invoice_says_so(): void
    {
        $since = $this->clock->now()->modify('-1 day');
        $this->account->touchPayment(702, $this->clock->now()->format('Y-m-d\TH:i:s'));
        $this->account->voidInvoice(503, $this->clock->now()->format('Y-m-d\TH:i:s'));
        $source = $this->source();

        $payments = $this->readAll($source, ImportKind::Payments, $since);
        $invoices = $this->readAll($source, ImportKind::Invoices);

        $this->assertSame(['702'], array_map(static fn (ImportedRecord $record): string => $record->outsideId, $payments));
        $allocations = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), '/paymentAllocations')));
        $this->assertCount(1, $allocations);
        $this->assertStringContainsString('PaymentId=702', $allocations[0]->url());
        $this->assertSame($this->clock->now()->format('Y-m-d'), $this->recordOf($invoices, '503')->fields[ImportFields::VOIDED_ON]);
        $this->assertArrayNotHasKey(ImportFields::VOIDED_ON, $this->recordOf($invoices, '501')->fields);
    }

    /**
     * A donation's payment says so by the map, and one allocated to nothing is read with no call for its
     * allocations.
     */
    public function test_a_donations_payment_says_so_and_an_unallocated_payment_reads_no_allocations(): void
    {
        $date = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        $this->account->holdPayment(950, 101, $date, 25.0, 'Check', null, [], 'DonationPayment');

        $payments = $this->readAll($this->source(), ImportKind::Payments);

        $this->assertSame(ImportFields::DONATION, $this->recordOf($payments, '950')->fields[ImportFields::PAYMENT_KIND]);
        $this->assertCount(0, array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), 'PaymentId=950')));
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
     * Every record of a kind, read to its end, in order.
     *
     * @param  ImportSourceInterface  $source  The source.
     * @param  ImportKind  $kind  The kind.
     * @param  ?\DateTimeImmutable  $changedSince  Only what changed since then; null for everything.
     * @return list<ImportedRecord>
     */
    private function readAll(ImportSourceInterface $source, ImportKind $kind, ?\DateTimeImmutable $changedSince = null): array
    {
        $records = [];
        $cursor = null;
        do {
            $page = $source->read(new ImportRequest($kind, $cursor, $changedSince));
            $this->assertInstanceOf(ImportPage::class, $page, $page instanceof Refusal ? $page->message.' '.$page->devMessage : '');
            foreach ($page->records as $record) {
                $records[] = $record;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $records;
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
        $this->assertCount(1, $found);

        return $found[0];
    }

    /**
     * A contact added or removed during a read shifts no other: every id is read first and the contacts
     * then by id, so one removed after its page is read leaves the rest whole, one added waits for the
     * next run, and nothing is read twice.
     */
    public function test_a_contact_added_or_removed_during_a_read_shifts_no_other(): void
    {
        $source = $this->source();
        $read = [];

        $page = $source->read(new ImportRequest(ImportKind::People, null, null, 2));
        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame([], $page->records, 'The first read is the ids alone.');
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
        $lists = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => $request->method() === 'GET'));
        $this->assertCount(1, array_filter($lists, static fn (Request $request): bool => str_contains($request->url(), 'idsOnly=true')), 'The ids are read once, at the start.');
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
     * A name in the map that the account has no field for stops every read, never reading as empty, and
     * its own test names it from the account's list of fields.
     */
    public function test_a_mistyped_name_in_the_map_stops_the_read_and_its_own_test_names_it(): void
    {
        $mistyped = str_replace('"Renewal due"', '"Renewal dew"', self::FIELD_MAP);
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => $mistyped]);

        $ids = $source->read(new ImportRequest(ImportKind::Memberships));
        $this->assertInstanceOf(ImportPage::class, $ids);
        $page = $source->read(new ImportRequest(ImportKind::Memberships, $ids->nextCursor));
        $outcome = $source->selfTest();

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Unavailable, $page->code);
        $this->assertStringContainsString('Renewal dew', $page->message);
        $this->assertFalse($outcome->passed);
        $this->assertStringContainsString('Renewal dew', $outcome->detail);
        $this->assertTrue($this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP])->selfTest()->passed, 'The map as surveyed passes.');
    }

    /**
     * A refresh that names its people reads only those contacts, by id, with no list of every id.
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
     * A kind it does not read is refused.
     */
    public function test_a_kind_it_does_not_read_is_refused(): void
    {
        $page = $this->source()->read(new ImportRequest(ImportKind::Events));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Malformed, $page->code);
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
