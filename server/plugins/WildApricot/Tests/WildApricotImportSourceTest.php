<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginDetail;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\PluginStore;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\ImportType;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\FieldMap;
use Plugins\WildApricot\WildApricotImportSource;
use Tests\Support\Integrations\Conformance\ImportSourceInterfaceConformance;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The mirror's source passes the `importSourceInterface` conformance suite against the account's API faked
 * in the shapes the account gives ({@see RecordedAccount}; docs/design.md INT-5, MIG-2): it reads a
 * contact as a person and the membership it holds as a membership by the field map, whether or not that
 * membership is switched on; it reads every invoice and payment from the account's paged lists, held to
 * the account's own counts, in outline or in full; it takes nothing of a card but four digits of the one
 * shape; a page of contacts the account does not answer in time is asked for again at half the size,
 * each in a call of its own with the whole of the time a call has, down to one contact; and it reads
 * nothing at all while the map is not set or cannot be read, nor without a key.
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
            "chatAccount": {"from": "slackid", "matches": "^U[A-Z0-9]{8,10}$"},
            "subscriptionReference": {"from": "Paypal Subscription ID", "matches": "^I-[A-Z0-9]{12}$"},
            "subscriptionPayerEmail": "Paypal Email",
            "groups": "Group participation"
          },
          "memberships": {
            "planRef": "MembershipLevel.Id",
            "paidThrough": "Renewal due",
            "inForce": "MembershipEnabled",
            "memberSince": "Member since",
            "renewsAutomatically": {"from": "MemberRenewalType", "equals": "Automatic", "falseValues": ["Manual"]},
            "status": {"from": "Status", "values": {"Active": "good", "PendingRenewal": "grace", "Lapsed": "lapsed", "PendingNew": "pending", "PendingUpgrade": "good"}}
          },
          "invoices": {
            "personRef": "Contact.Id",
            "raisedOn": "DocumentDate",
            "paidAmount": "PaidAmount",
            "total": "Value",
            "invoiceType": {"from": "OrderType", "values": {"MembershipRenewal": "renewal", "MembershipApplication": "joining", "MembershipLevelChange": "planChange", "EventRegistration": "checkout", "Undefined": "byHand"}}
          },
          "invoiceLines": {
            "words": "Notes",
            "amount": "Value",
            "type": {"from": "OrderDetailType", "values": {"MemberLevel": "membershipTerm", "EventRegistration": "classSeat", "Unspecified": "fee"}}
          },
          "payments": {
            "personRef": "Contact.Id",
            "amount": "Value",
            "receivedOn": "DocumentDate",
            "paymentMethod": {"from": "Tender.Name", "values": {"Credit card": "plugin", "Recurring card payment": "plugin", "Cash": "cash", "Check": "check"}},
            "cardLastDigits": "PaymentMethodID",
            "note": "PublicComment",
            "refundedAmount": "RefundedAmount",
            "paymentType": {"from": "Type", "values": {"DonationPayment": "donation"}}
          }
        }
        JSON;

    /** How many contacts the account holds, and how many of them carry a level. */
    private const int CONTACTS = 5;

    private const int WITH_A_LEVEL = 3;

    /** How many member groups the account holds. */
    private const int GROUPS = 3;

    /** How many invoices and payments the account holds. */
    private const int INVOICES = 3;

    private const int PAYMENTS = 2;

    /** How many events the account holds. */
    private const int EVENTS = 3;

    /** The account's level the members of the faked account hold. */
    private const int LEVEL = 7;

    /** How many membership levels the account holds. */
    private const int LEVELS = 2;

    private RecordedAccount $account;

    private SteppingClock $clock;

    /** The source as a writer of the roll, made at its first use in a test. */
    private ?WildApricotImportSource $writer = null;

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
        for ($id = 1; $id <= self::GROUPS; $id++) {
            $this->account->holdGroup(300 + $id, "Sample group {$id}");
        }
        $this->account->holdLevel(self::LEVEL, 'Sample level');
        $this->account->holdLevel(8, 'Sample annual level', ['MembershipFee' => 600.0, 'RenewalPeriod' => ['Kind' => 'EveryNYears', 'StartFromJoinDate' => true]]);
        $date = $this->clock->now()->modify('-5 days')->format('Y-m-d\T00:00:00');
        for ($id = 1; $id <= self::INVOICES; $id++) {
            $this->account->holdInvoice(500 + $id, 100 + $id, $date, [['Value' => 20.0, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Locker', 'Taxes' => null]]);
        }
        for ($id = 1; $id <= self::PAYMENTS; $id++) {
            $this->account->holdPayment(700 + $id, 100 + $id, $date, 20.0, 'Check', '', [500 + $id => 20.0]);
        }
        for ($id = 1; $id <= self::EVENTS; $id++) {
            $start = $this->clock->now()->modify(($id * 10 - 15).' days')->setTimezone(new \DateTimeZone('-05:00'));
            $this->account->holdEvent(
                RecordedAccount::event(400 + $id, "Sample event {$id}", $start->format('Y-m-d\TH:i:sP'), $start->modify('+2 hours')->format('Y-m-d\TH:i:sP'), ['Details' => ['RegistrationTypes' => [RecordedAccount::ticket(40, 'Everyone', 10.0)]]]),
                RecordedAccount::registration(4000 + $id, 400 + $id, 101, 40),
            );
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
     * How many records of a type the account holds: every contact is a person, and every contact that
     * carries a level a membership, switched on or not.
     *
     * @param  ImportType  $type  The type.
     */
    #[\Override]
    protected function heldOf(ImportType $type): int
    {
        return match ($type) {
            ImportType::People => self::CONTACTS,
            ImportType::Invoices => self::INVOICES,
            ImportType::Payments => self::PAYMENTS,
            ImportType::Groups => self::GROUPS,
            ImportType::Plans => self::LEVELS,
            ImportType::Events => self::EVENTS,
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
            $result = $this->account->http->withToken('recorded-token-'.$this->account->tokensIssued)->get('https://api.wildapricot.org/v2.3/accounts/'.RecordedAccount::ACCOUNT_ID.$path)->json();
            $this->assertIsArray($result);

            return $result;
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
            'Paypal Subscription ID' => 'I-SAMPLE0REED1',
            'Paypal Email' => 'reed-payer@example.org',
            'Member since' => RecordedAccount::memberSince($this->clock->now()->modify('-900 days')),
            'Renewal due' => RecordedAccount::renewalDue($this->clock->now()->modify('+27 days')),
        ], renewal: 'Automatic'));
        $source = $this->source();

        $counted = $source->fetch(new ImportRequest(ImportType::People));
        $this->assertInstanceOf(ImportPage::class, $counted);
        $this->assertSame([], $counted->records, 'The first page checks the map and counts the contacts.');
        $ids = $source->fetch(new ImportRequest(ImportType::People, $counted->nextCursor));
        $this->assertInstanceOf(ImportPage::class, $ids);
        $this->assertSame([], $ids->records, 'The next reads the ids alone.');
        $people = $source->fetch(new ImportRequest(ImportType::People, $ids->nextCursor));
        $memberships = $this->readAll($source, ImportType::Memberships);

        $this->assertInstanceOf(ImportPage::class, $people);
        $this->assertSame('901', $people->records[self::CONTACTS]->externalId, 'The contacts are read in the order of their ids.');
        $this->assertSame([
            ImportFields::NAME => 'Reed Sample',
            ImportFields::EMAIL => 'contact-901@example.org',
            ImportFields::PHONE => null,
            ImportFields::HOUSEHOLD_REFERENCE => '55',
            ImportFields::HOUSEHOLD_PAYER => true,
            ImportFields::CHAT_ACCOUNT => 'U07QX4RT2L',
            ImportFields::SUBSCRIPTION_REFERENCE => 'I-SAMPLE0REED1',
            ImportFields::SUBSCRIPTION_PAYER_EMAIL => 'reed-payer@example.org',
        ], $people->records[self::CONTACTS]->fields);
        $this->assertNotNull($people->records[self::CONTACTS]->changedAt);
        $this->assertNull($people->nextCursor, 'The page that reads the last id is the last.');
        $this->assertSame([
            ImportFields::PLAN_REFERENCE => '9',
            ImportFields::PAID_THROUGH => $this->clock->now()->modify('+27 days')->format('Y-m-d'),
            ImportFields::IN_FORCE => true,
            ImportFields::MEMBER_SINCE => $this->clock->now()->modify('-900 days')->format('Y-m-d'),
            ImportFields::RENEWS_AUTOMATICALLY => true,
            ImportFields::STATUS => 'good',
            ImportFields::PERSON_REFERENCE => '901',
        ], $this->recordOf($memberships, '901:9')->fields, 'The first day joined is memberSince, and no first day of a span is given.');
        $this->assertNull($this->recordOf($memberships, '901:9')->changedAt, 'A profile\'s last change says nothing of a membership.');
    }

    /**
     * A contact's member groups are given by id, in the order listed and with no day, and each group of the
     * account by its name alone.
     */
    public function test_a_contacts_member_groups_are_given_by_id_and_each_group_by_its_name(): void
    {
        $this->account->hold(RecordedAccount::contact(930, 'Grouped', $this->clock->now(), 7, ['Group participation' => RecordedAccount::inGroups([302 => 'Sample group 2', 301 => 'Sample group 1'])]));
        $source = $this->source();

        $people = $this->readAll($source, ImportType::People);
        $groups = $this->readAll($source, ImportType::Groups);

        $fields = $this->recordOf($people, '930')->fields;
        $this->assertSame(['302', '301'], [$fields[ImportFields::groupField(0)] ?? null, $fields[ImportFields::groupField(1)] ?? null]);
        $this->assertSame([], array_values(array_filter(array_keys($fields), static fn (string $name): bool => str_ends_with($name, '.since'))), 'The account gives no day a contact joined a group.');
        $this->assertSame([], array_values(array_filter(array_keys($this->recordOf($people, '101')->fields), static fn (string $name): bool => str_starts_with($name, ImportFields::GROUPS))), 'A contact in no group gives none.');
        $this->assertSame([['301', [ImportFields::NAME => 'Sample group 1', ImportFields::DESCRIPTION => null]], ['302', [ImportFields::NAME => 'Sample group 2', ImportFields::DESCRIPTION => null]], ['303', [ImportFields::NAME => 'Sample group 3', ImportFields::DESCRIPTION => null]]], array_map(static fn (ImportedRecord $record): array => [$record->externalId, $record->fields], $groups), 'A group is its id and its name, and no description where it has none.');
    }

    /**
     * A group carries its description where it has one.
     */
    public function test_a_group_carries_its_description(): void
    {
        $this->account->holdGroup(399, 'Laser cutter', 'Safe use of the laser cutter.');

        $groups = $this->readAll($this->source(), ImportType::Groups);

        $this->assertSame([ImportFields::NAME => 'Laser cutter', ImportFields::DESCRIPTION => 'Safe use of the laser cutter.'], $this->recordOf($groups, '399')->fields);
    }

    /**
     * The levels are read as plans, each field mapped, the fee in minor units of the account's currency; a
     * period of every N years is yearly with a count of one or none, marked as assumed with none, and its own
     * word with another count; a bundle gives its limit, or none.
     */
    public function test_the_levels_are_read_as_plans_with_each_field_mapped(): void
    {
        $this->account->holdLevel(9, 'Family', ['Description' => 'Up to four people.', 'Type' => 'Bundle', 'BundleMembersLimit' => 4, 'MembershipFee' => 1234.5, 'RenewalPeriod' => ['Kind' => 'EveryNYears', 'YearsCount' => 1, 'StartFromJoinDate' => true, 'ApplicationReview' => ['AdminApprovalRequired' => true]]]);
        $this->account->holdLevel(10, 'Two years', ['MembershipFee' => 90.0, 'RenewalPeriod' => ['Kind' => 'EveryNYears', 'YearsCount' => 2, 'StartFromJoinDate' => false]]);
        $this->account->holdLevel(11, 'Open bundle', ['Type' => 'Bundle', 'RenewalPeriod' => ['Kind' => 'TwiceAYear', 'StartFromJoinDate' => true]]);
        $this->account->holdLevel(12, 'No fee', ['MembershipFee' => null]);

        $plans = $this->readAll($this->source(), ImportType::Plans);

        $this->assertSame([
            ImportFields::NAME => 'Family', ImportFields::DESCRIPTION => 'Up to four people.', ImportFields::PLAN_PRICE => 123450, ImportFields::CURRENCY => 'USD', ImportFields::PLAN_TERM => ImportFields::TERM_YEARLY,
            ImportFields::PLAN_TERM_ASSUMED => false, ImportFields::PLAN_RENEWS_FROM_JOIN => true, ImportFields::PEOPLE_COVERED => 4, ImportFields::NEEDS_APPROVAL => true,
        ], $this->recordOf($plans, '9')->fields);
        $this->assertSame([5000, ImportFields::TERM_MONTHLY, 1, false], array_map(fn (string $field): mixed => $this->recordOf($plans, (string) self::LEVEL)->fields[$field], [ImportFields::PLAN_PRICE, ImportFields::PLAN_TERM, ImportFields::PEOPLE_COVERED, ImportFields::PLAN_TERM_ASSUMED]));
        $this->assertSame([ImportFields::TERM_YEARLY, true], [$this->recordOf($plans, '8')->fields[ImportFields::PLAN_TERM], $this->recordOf($plans, '8')->fields[ImportFields::PLAN_TERM_ASSUMED]], 'Every N years with no count is read as yearly, and says so.');
        $this->assertSame(['everyNYears', false], [$this->recordOf($plans, '10')->fields[ImportFields::PLAN_TERM], $this->recordOf($plans, '10')->fields[ImportFields::PLAN_RENEWS_FROM_JOIN]]);
        $this->assertSame(['twiceAYear', null], [$this->recordOf($plans, '11')->fields[ImportFields::PLAN_TERM], $this->recordOf($plans, '11')->fields[ImportFields::PEOPLE_COVERED]]);
        $this->assertNull($this->recordOf($plans, '12')->fields[ImportFields::PLAN_PRICE], 'A level with no fee gives no price.');
    }

    /**
     * A map that reads no contact's groups reads no group, and one that reads them in a way other than one
     * place alone is refused.
     */
    public function test_a_map_without_groups_reads_none_and_one_that_reads_them_otherwise_is_refused(): void
    {
        $map = json_decode(self::FIELD_MAP, true, 8, JSON_THROW_ON_ERROR);
        unset($map['people'][ImportFields::GROUPS]);
        $withoutGroups = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => json_encode($map, JSON_THROW_ON_ERROR)]);

        $page = $withoutGroups->fetch(new ImportRequest(ImportType::Groups));

        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame([[], null, 'The field map names no groups field, so no certification is brought.'], [$page->records, $page->nextCursor, $page->skippedReason]);
        $this->assertSame([], $this->account->requests());
        $this->assertSame(['Certifications can\'t be brought'], array_map(static fn (PluginProblem $problem): string => $problem->title, $withoutGroups->problems()), 'Its page says so too.');
        $this->assertSame([], $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP])->problems());
        $map['people'][ImportFields::GROUPS] = ['from' => 'Group participation', 'values' => ['301' => 'laser']];
        $this->assertSame('The field map\'s people says where groups comes from as one place alone: the list of the member groups a contact is in.', FieldMap::read(json_encode($map, JSON_THROW_ON_ERROR)));
    }

    /**
     * A contact that never had a level is read as a person and gives no membership.
     */
    public function test_a_contact_that_never_had_a_level_is_read_as_a_person_and_gives_no_membership(): void
    {
        $people = $this->readAll($this->source(), ImportType::People);
        $memberships = $this->readAll($this->source(), ImportType::Memberships);

        $this->assertSame([
            ImportFields::NAME => 'Name4 Sample',
            ImportFields::EMAIL => 'contact-104@example.org',
            ImportFields::PHONE => null,
        ], $this->recordOf($people, '104')->fields, 'A field the contact does not carry is not given, and nothing stops the read.');
        $this->assertSame(['101:7', '102:7', '103:7'], array_map(static fn (ImportedRecord $record): string => $record->externalId, $memberships));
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

        $people = $this->readAll($this->source(), ImportType::People);
        $memberships = $this->readAll($this->source(), ImportType::Memberships);

        $this->assertFalse($this->recordOf($memberships, '910:8')->fields[ImportFields::IN_FORCE], 'A membership switched off still gives its record, so it is never read as gone.');
        $this->assertSame('lapsed', $this->recordOf($memberships, '910:8')->fields[ImportFields::STATUS]);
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

        $people = $this->readAll($this->source(), ImportType::People);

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

        $invoices = $this->readAll($source, ImportType::Invoices);
        $payments = $this->readAll($source, ImportType::Payments);

        $this->assertSame([
            ImportFields::PERSON_REFERENCE => '101',
            ImportFields::RAISED_ON => $this->clock->now()->modify('-2 days')->format('Y-m-d'),
            ImportFields::PAID_AMOUNT => 4825,
            ImportFields::TOTAL => 4825,
            ImportFields::INVOICE_TYPE => 'renewal',
            ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Membership',
            ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => 5000,
            ImportFields::lineField(0, ImportFields::LINE_TYPE) => 'membershipTerm',
            ImportFields::taxField(0, 0, ImportFields::TAX_NAME) => 'Sales tax',
            ImportFields::taxField(0, 0, ImportFields::TAX_RATE) => 75000,
            ImportFields::taxField(0, 0, ImportFields::TAX_AMOUNT) => 375,
            ImportFields::lineField(1, ImportFields::LINE_WORDS) => 'Early',
            ImportFields::lineField(1, ImportFields::LINE_AMOUNT) => -550,
            ImportFields::lineField(1, ImportFields::LINE_TYPE) => null,
        ], $this->recordOf($invoices, '900')->fields);
        $this->assertSame([
            ImportFields::PERSON_REFERENCE => '101',
            ImportFields::AMOUNT => 4825,
            ImportFields::RECEIVED_ON => $this->clock->now()->modify('-2 days')->format('Y-m-d'),
            ImportFields::PAYMENT_METHOD => 'plugin',
            ImportFields::REFUNDED_AMOUNT => 500,
            ImportFields::PAYMENT_TYPE => null,
            ImportFields::CARD_LAST_DIGITS => '4242',
            ImportFields::paysField(0) => '900',
            ImportFields::paysAmountField(0) => 4825,
            ImportFields::refundField(0, ImportFields::REFUND_ID) => '6307',
            ImportFields::refundField(0, ImportFields::REFUND_AMOUNT) => 500,
            ImportFields::refundField(0, ImportFields::REFUND_GIVEN_BACK_ON) => $this->clock->now()->modify('-2 days')->format('Y-m-d'),
        ], $this->recordOf($payments, '901')->fields, 'The allocation to a refund pays no invoice and gives the refund, its share and its day; a note never written is not given.');
        $this->assertSame('Thank you', $this->recordOf($payments, '902')->fields[ImportFields::NOTE]);
        $byId = array_filter($this->account->requests(), static fn (Request $request): bool => preg_match('#/invoices/\d+$#', (string) parse_url($request->url(), PHP_URL_PATH)) === 1);
        $this->assertCount(self::INVOICES + 1, $byId, 'Each invoice is read by its id, since its list carries no lines.');
    }

    /**
     * A refund the account allocated to two payments is given on each, with its own share and its day,
     * read from the allocations at no call of its own.
     */
    public function test_a_refund_allocated_to_two_payments_is_given_on_each_with_its_own_share_and_no_call_of_its_own(): void
    {
        $date = $this->clock->now()->modify('-3 days')->format('Y-m-d\T00:00:00');
        $refundDay = $this->clock->now()->modify('-1 day')->format('Y-m-d\T00:00:00');
        $this->account->holdInvoice(910, 101, $date, [['Value' => 60.0, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Cubby', 'Taxes' => null]], 60.0);
        $this->account->holdPayment(911, 101, $date, 40.0, 'Check', '', [910 => 40.0]);
        $this->account->holdPayment(912, 101, $date, 20.0, 'Check', '', [910 => 20.0]);
        $this->account->refund(911, 40.0, $refundDay, 77);
        $this->account->refund(912, 20.0, $refundDay, 77);
        $source = $this->source();

        $payments = $this->readAll($source, ImportType::Payments);

        foreach ([['911', 4000], ['912', 2000]] as [$id, $share]) {
            $fields = $this->recordOf($payments, $id)->fields;
            $this->assertSame(['77', $share, $this->clock->now()->modify('-1 day')->format('Y-m-d')], [
                $fields[ImportFields::refundField(0, ImportFields::REFUND_ID)] ?? null,
                $fields[ImportFields::refundField(0, ImportFields::REFUND_AMOUNT)] ?? null,
                $fields[ImportFields::refundField(0, ImportFields::REFUND_GIVEN_BACK_ON)] ?? null,
            ]);
        }
        $refundReads = array_filter($this->account->requests(), static fn (Request $request): bool => str_contains((string) parse_url($request->url(), PHP_URL_PATH), '/refunds'));
        $this->assertSame([], $refundReads, 'No refund is read by its id: the allocation gives its share and its day.');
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

        $whole = $this->readAll($this->source(), ImportType::Payments);
        $outline = $this->readAll($this->source(), ImportType::Payments, outline: true);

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

        $invoices = $this->readAll($this->source(), ImportType::Invoices);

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

        $payments = $this->readAll($source, ImportType::Payments);
        $outline = $this->readAll($source, ImportType::Payments, outline: true);
        $mistyped = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace('"RefundedAmount"', '"RefundAmount"', self::FIELD_MAP)])->fetch(new ImportRequest(ImportType::Payments));
        $this->assertInstanceOf(Refusal::class, $mistyped);

        foreach ($shapes as $id => [, , $digits]) {
            $this->assertSame($digits, $this->recordOf($payments, (string) $id)->fields[ImportFields::CARD_LAST_DIGITS] ?? null, "Payment {$id} gives its digits only from the one shape.");
            $this->assertSame(1000, $this->recordOf($payments, (string) $id)->fields[ImportFields::AMOUNT], 'The payment still comes.');
        }
        $elsewhere = [...$payments, ...$outline];
        foreach ($elsewhere as $index => $record) {
            if (isset($record->fields[ImportFields::CARD_LAST_DIGITS])) {
                $elsewhere[$index] = new ImportedRecord($record->type, $record->externalId, array_diff_key($record->fields, [ImportFields::CARD_LAST_DIGITS => true]), $record->changedAt);
            }
        }
        foreach (['Card on file 7311 9902 4400', '42424', 'card ending with'] as $text) {
            $this->assertFalse(self::holdsText($text, $payments, [$mistyped]), 'A method\'s text of another shape is in a record or a refusal.');
            $this->assertFalse(self::holdsText($text, $outline, []), 'A method\'s text of another shape is in an outline.');
        }
        foreach (['4242', '1881', '5100'] as $digits) {
            $this->assertFalse(self::holdsText($digits, $elsewhere, [$mistyped]), 'A card\'s digits are anywhere but its own field.');
        }
        $planted = [new ImportedRecord(ImportType::Payments, '1', [ImportFields::NOTE => 'Card on file 7311 9902 4400'])];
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
            $page = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace($from, $to, self::FIELD_MAP)])->fetch(new ImportRequest(ImportType::People));

            $this->assertInstanceOf(Refusal::class, $page, $to);
            $this->assertStringContainsString($named, $page->message);
        }
        $this->assertSame([], $this->account->requests(), 'A map refused for what it is reads nothing.');

        $bySystemCode = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace('"phone": "Phone"', '"phone": "'.RecordedAccount::FIELDS['Note'].'"', self::FIELD_MAP)]);
        $page = $bySystemCode->fetch(new ImportRequest(ImportType::People));
        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertStringContainsString('admin\'s own note', $page->message, 'A note named by its system code is found from the account\'s fields.');
        $this->assertFalse($bySystemCode->selfTest()->passed);
    }

    /**
     * A map that reads a field by its place in the contact's own list of fields is refused at a run's first
     * page and by its own test, before any call, naming the entry.
     */
    public function test_a_map_that_reads_into_the_contacts_own_list_of_fields_is_refused_and_reads_nothing(): void
    {
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace('"phone": "Phone",', '"phone": "FieldValues.0.Value",', self::FIELD_MAP)]);

        $page = $source->fetch(new ImportRequest(ImportType::People));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertStringContainsString('reads phone from inside FieldValues', $page->message);
        $this->assertSame([], $this->account->requests(), 'A map refused for what it is reads nothing.');
        $this->assertFalse($source->selfTest()->passed);
    }

    /**
     * A map that reads the field an access card's number is in for another entry, naming that field once
     * by its name and once by its system code, is refused from the account's fields, naming the entry.
     */
    public function test_a_map_that_reads_a_cards_field_by_another_name_for_another_entry_is_refused(): void
    {
        $twoWays = [
            ['"subscriptionPayerEmail": "Paypal Email",', '"subscriptionPayerEmail": "Paypal Email", "accessCard": "'.RecordedAccount::FIELDS['Paypal Email'].'",', 'people subscriptionPayerEmail'],
            ['"householdRef": "Bundle ID",', '"householdRef": "Bundle ID", "secondAccessCard": "'.RecordedAccount::FIELDS['Bundle ID'].'",', 'people householdRef'],
        ];
        foreach ($twoWays as [$from, $to, $named]) {
            $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace($from, $to, self::FIELD_MAP)]);
            $page = $source->fetch(new ImportRequest(ImportType::People));

            $this->assertInstanceOf(Refusal::class, $page, $to);
            $this->assertStringContainsString("an access card's number is in for {$named},", $page->message);
            $this->assertFalse($source->selfTest()->passed);
        }
    }

    /**
     * An outline gives each document as its list shows it at no call for each.
     */
    public function test_an_outline_gives_each_document_as_its_list_shows_it_at_no_call_for_each(): void
    {
        $this->account->voidInvoice(503, $this->clock->now()->format('Y-m-d\TH:i:s'));
        $source = $this->source();

        $invoices = $this->readAll($source, ImportType::Invoices, outline: true);
        $payments = $this->readAll($source, ImportType::Payments, outline: true);

        $this->assertSame([
            ImportFields::PERSON_REFERENCE => '101',
            ImportFields::RAISED_ON => $this->clock->now()->modify('-5 days')->format('Y-m-d'),
            ImportFields::PAID_AMOUNT => 0,
            ImportFields::TOTAL => 2000,
            ImportFields::INVOICE_TYPE => 'renewal',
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

        $payments = $this->readAll($this->source(), ImportType::Payments, outline: true);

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

        $invoices = $this->readAll($source, ImportType::Invoices, onlyPeople: ['102', '104']);
        $payments = $this->readAll($source, ImportType::Payments, onlyPeople: ['102', '104']);

        $this->assertSame(['502', '950'], $this->sorted(array_map(static fn (ImportedRecord $record): string => $record->externalId, $invoices)));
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

        $payments = $this->readAll($this->source(), ImportType::Payments, outline: true);

        $this->assertCount(150 + self::PAYMENTS + 1, array_unique(array_map(static fn (ImportedRecord $record): string => $record->externalId, $payments)), 'The list read again holds the one added.');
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
            $read = $source->fetch(new ImportRequest(ImportType::Payments, $cursor, outline: true));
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
            $read = $source->fetch(new ImportRequest(ImportType::People, $cursor));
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
        foreach ([[ImportType::Payments, null], [ImportType::Invoices, null], [ImportType::Payments, ['101', '102']], [ImportType::Invoices, ['101']]] as [$type, $people]) {
            $source = $this->source();
            $records = [];
            $cursor = null;
            do {
                $before = count(array_filter($this->account->requests(), static fn (Request $request): bool => $request->url() !== AccountApi::TOKEN_URL));
                $page = $source->fetch(new ImportRequest($type, $cursor, onlyPeople: $people));
                $this->assertInstanceOf(ImportPage::class, $page);
                $after = count(array_filter($this->account->requests(), static fn (Request $request): bool => $request->url() !== AccountApi::TOKEN_URL));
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

        $this->readAll($source, ImportType::People);
        $this->readAll($source, ImportType::Memberships);
        $this->readAll($source, ImportType::Invoices, outline: true);
        $this->readAll($source, ImportType::Payments, outline: true);

        $calls = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => $request->url() !== AccountApi::TOKEN_URL));
        // Each type of contacts: the fields, the count, the ids, ten pages of 25; each outline: the time zone, two counts, three pages of 100.
        $this->assertSame(25, WildApricotImportSource::PAGE_SIZE);
        $this->assertCount(2 * (3 + 10) + 2 * (3 + 3), $calls);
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

        $first = $source->fetch(new ImportRequest(ImportType::Invoices, null, null, 100, ['102']));

        $this->assertInstanceOf(ImportPage::class, $first);
        $this->assertSame([], $first->records, 'The one invoice of the contact was removed before it was read, and the list counted again holds none.');
        $this->assertNull($first->nextCursor);
        $listed = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), '/invoices?')));
        $this->assertNotSame([], $listed);
        foreach ($listed as $request) {
            $this->assertStringContainsString('contactId=102', $request->url());
        }
        $payments = $source->fetch(new ImportRequest(ImportType::Payments, null, null, 1, ['102']));
        $this->assertInstanceOf(ImportPage::class, $payments);
        $this->assertInstanceOf(Refusal::class, $source->fetch(new ImportRequest(ImportType::Invoices, (string) $payments->nextCursor)), 'A cursor of payments is no cursor of invoices.');
    }

    /**
     * A map without money reads none and a mistyped property stops the read.
     */
    public function test_a_map_without_money_reads_none_and_a_mistyped_property_stops_the_read(): void
    {
        $withoutMoney = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::peopleOnlyMap()]);
        $page = $withoutMoney->fetch(new ImportRequest(ImportType::Payments));
        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame([[], null], [$page->records, $page->nextCursor]);
        $this->assertSame([], $this->account->requests());

        $mistyped = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => str_replace('"PaidAmount"', '"PayedAmount"', self::FIELD_MAP)]);
        $refused = $mistyped->fetch(new ImportRequest(ImportType::Invoices));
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

        $page = $source->fetch(new ImportRequest(ImportType::People, null, null, 2));
        $this->assertInstanceOf(ImportPage::class, $page);
        $page = $source->fetch(new ImportRequest(ImportType::People, $page->nextCursor, null, 2));
        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame([], $page->records, 'The first pages are the count and the ids alone.');
        $page = $source->fetch(new ImportRequest(ImportType::People, $page->nextCursor, null, 2));
        $this->assertInstanceOf(ImportPage::class, $page);
        $read = [...$read, ...array_map(static fn (ImportedRecord $record): string => $record->externalId, $page->records)];
        $this->account->remove(101);
        $this->account->remove(104);
        $this->account->hold(RecordedAccount::contact(3, 'Early', $this->clock->now()));
        while ($page->nextCursor !== null) {
            $page = $source->fetch(new ImportRequest(ImportType::People, $page->nextCursor, null, 2));
            $this->assertInstanceOf(ImportPage::class, $page);
            $read = [...$read, ...array_map(static fn (ImportedRecord $record): string => $record->externalId, $page->records)];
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
            foreach ([ImportType::People, ImportType::Memberships] as $type) {
                $page = $this->sourceWith($settings)->fetch(new ImportRequest($type));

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

        $page = $source->fetch(new ImportRequest(ImportType::People));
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

        $page = $source->fetch(new ImportRequest(ImportType::Memberships));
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

        foreach ([ImportType::People, ImportType::Memberships, ImportType::Invoices, ImportType::Payments] as $type) {
            $page = $source->fetch(new ImportRequest($type));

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
        $page = $this->source()->fetch(new ImportRequest(ImportType::People, null, null, 100, ['102', '104']));

        $this->assertInstanceOf(ImportPage::class, $page);
        $this->assertSame(['102', '104'], array_map(static fn (ImportedRecord $record): string => $record->externalId, $page->records));
        $this->assertNull($page->nextCursor);
        $this->assertCount(0, array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), 'idsOnly=true')));
    }

    /**
     * A page of contacts the account does not answer in time is asked for again at half the size, in the
     * next call, and the read goes on at the size that answered, which its page then shows; the size is
     * kept in the plugin's store once, at the end of the read, and not page by page.
     */
    public function test_a_page_that_times_out_is_asked_again_at_half_the_size_and_the_read_goes_on(): void
    {
        $this->holdMany(40);
        // A page of more than 10 does not answer in time, and a smaller one takes one and a half seconds a contact: too slow to grow.
        $this->account->timesOut = function (Request $request, float $seconds): bool {
            if ($this->askedFor($request) > 10) {
                return true;
            }
            $this->clock->advance($this->askedFor($request) * 1_500_000);

            return false;
        };
        $store = new MemoryPluginStore;
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP], $store);
        $this->assertSame('25 to begin with, since none have been read yet', $this->getDetail($source, 'Contacts read at a time'));

        $calls = 0;
        $cursor = null;
        $read = [];
        do {
            $before = count($this->contactPages());
            $page = $source->fetch(new ImportRequest(ImportType::People, $cursor));
            $this->assertInstanceOf(ImportPage::class, $page, $page instanceof Refusal ? $page->message : '');
            $this->assertLessThanOrEqual(1, count($this->contactPages()) - $before, 'Each call asks for one page at most.');
            $read = [...$read, ...array_map(static fn (ImportedRecord $record): string => $record->externalId, $page->records)];
            $cursor = $page->nextCursor;
            if ($cursor !== null) {
                $this->assertNull($store->get('contactPageSize'), 'Nothing is kept before the read ends.');
                $this->assertNull($store->get('contactPageSizeLeast'), 'Nothing is kept before the read ends.');
            }
            $calls++;
        } while ($cursor !== null && $calls < 100);

        $this->assertSame(array_map(strval(...), [...range(101, 100 + self::CONTACTS), ...range(1001, 1040)]), $read, 'Every contact is read, once, in the order of their ids.');
        $this->assertSame(6, $store->get('contactPageSize'));
        $this->assertSame(6, $store->get('contactPageSizeLeast'), 'A read that settled at its least keeps the least as the size it settled at.');
        $this->assertSame([25, 12, 6, 6, 6, 6, 6, 6, 6, 3], array_map($this->askedFor(...), $this->contactPages()), 'The page of 25 and then of 12 ran out of time; the rest went on at 6.');
        $this->assertSame('6 in the last read, since the account was slow to answer more at once', $this->getDetail($source, 'Contacts read at a time'));
    }

    /**
     * After a slow minute has taken the page down to one contact, pages that answer quickly grow it back,
     * doubling after each three quick pages in a row, up to the size it began with; its page says it went
     * down and came back.
     */
    public function test_the_page_size_grows_back_after_a_slow_minute(): void
    {
        $this->holdMany(150);
        $slow = true;
        $answeredAtOne = 0;
        $this->account->timesOut = function (Request $request, float $seconds) use (&$slow, &$answeredAtOne): bool {
            $asked = $this->askedFor($request);
            if ($asked === 0) {
                return false;
            }
            if ($slow && $asked > 1) {
                return true;
            }
            if ($slow && ++$answeredAtOne === 2) {
                // The slow minute is over after two pages of one contact.
                $slow = false;
            }

            return false;
        };
        $store = new MemoryPluginStore;
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP], $store);

        $read = $this->readContactsToTheEnd($source);

        $this->assertSame(array_map(strval(...), [...range(101, 100 + self::CONTACTS), ...range(1001, 1150)]), $read, 'Every contact is read, once, in the order of their ids.');
        $this->assertSame(
            [25, 12, 6, 3, 1, 1, 1, 2, 2, 2, 4, 4, 4, 8, 8, 8, 16, 16, 16, 25, 25, 12],
            array_map($this->askedFor(...), $this->contactPages()),
            'Down to one while the account was slow, then doubled after each three quick pages, up to 25.',
        );
        $this->assertSame('25 in the last read; reduced to 1 earlier in the read because the account responded slowly', $this->getDetail($source, 'Contacts read at a time'));
    }

    /**
     * A page that answers, but slowly, counts against growing: the size stays where it answered.
     */
    public function test_a_page_that_answers_slowly_does_not_grow_the_size(): void
    {
        $this->holdMany(60);
        $this->account->timesOut = function (Request $request, float $seconds): bool {
            $asked = $this->askedFor($request);
            if ($asked > 6) {
                return true;
            }
            // Just past a quarter of the call's time, for every page that answers.
            $this->clock->advance($asked === 0 ? 0 : (int) (WildApricotImportSource::QUICK_SECONDS * 1_000_000) + 1);

            return false;
        };
        $source = $this->source();

        $this->readContactsToTheEnd($source);

        $sizes = array_map($this->askedFor(...), $this->contactPages());
        $this->assertSame([25, 12, 6], array_slice($sizes, 0, 3));
        $this->assertSame([6], array_values(array_unique(array_slice($sizes, 2, -1))), 'Every later page asks for 6, none for more.');
    }

    /**
     * One contact that still does not answer in time gives the read up, and the refusal names every size
     * tried; with no page answered, no size is kept.
     */
    public function test_one_contact_that_still_times_out_gives_the_read_up_with_the_sizes_it_tried(): void
    {
        $this->holdMany(40);
        $this->account->timesOut = fn (Request $request, float $seconds): bool => $this->askedFor($request) > 0;
        $store = new MemoryPluginStore;
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP], $store);

        $cursor = null;
        $calls = 0;
        do {
            $page = $source->fetch(new ImportRequest(ImportType::People, $cursor));
            $cursor = $page instanceof ImportPage ? $page->nextCursor : null;
            $calls++;
        } while ($cursor !== null && $calls < 100);

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Unavailable, $page->code);
        $this->assertSame('The account did not answer in time even for one contact, so the read is given up. Pages of 25, 12, 6, 3 and 1 contacts were tried.', $page->message);
        $this->assertSame([25, 12, 6, 3, 1], array_map($this->askedFor(...), $this->contactPages()));
        $this->assertNull($store->get('contactPageSize'));
        $this->assertNull($store->get('contactPageSizeLeast'));
    }

    /**
     * A read that settles at the sizes the last one settled at writes nothing to the plugin's store, so
     * the audit trail gains no entry for a value that did not change.
     */
    public function test_a_read_that_settles_where_the_last_one_did_writes_nothing_to_the_store(): void
    {
        $this->holdMany(40);
        // A page of more than 10 does not answer in time, and a smaller one is too slow to grow.
        $this->account->timesOut = function (Request $request, float $seconds): bool {
            if ($this->askedFor($request) > 10) {
                return true;
            }
            $this->clock->advance($this->askedFor($request) * 1_500_000);

            return false;
        };
        $store = new class implements PluginStore
        {
            /** How many times a value was kept or forgotten. */
            public int $writes = 0;

            /** The values, in memory. */
            private MemoryPluginStore $values;

            /**
             * Begin with nothing kept.
             */
            public function __construct()
            {
                $this->values = new MemoryPluginStore;
            }

            /**
             * The value under a key.
             *
             * @param  string  $key  The key.
             * @return string|int|float|bool|array<array-key, mixed>|null
             */
            #[\Override]
            public function get(string $key): string|int|float|bool|array|null
            {
                return $this->values->get($key);
            }

            /**
             * Keep a value under a key, counting the write.
             *
             * @param  string  $key  The key.
             * @param  string|int|float|bool|array<array-key, mixed>  $value  The value.
             */
            #[\Override]
            public function put(string $key, string|int|float|bool|array $value): void
            {
                $this->writes++;
                $this->values->put($key, $value);
            }

            /**
             * The secret under a key.
             *
             * @param  string  $key  The key.
             */
            #[\Override]
            public function getSecret(string $key): ?string
            {
                return $this->values->getSecret($key);
            }

            /**
             * Keep a secret under a key, counting the write.
             *
             * @param  string  $key  The key.
             * @param  string  $secret  The secret.
             */
            #[\Override]
            public function putSecret(string $key, #[\SensitiveParameter] string $secret): void
            {
                $this->writes++;
                $this->values->putSecret($key, $secret);
            }

            /**
             * Keep nothing under a key, counting the write.
             *
             * @param  string  $key  The key.
             */
            #[\Override]
            public function forget(string $key): void
            {
                $this->writes++;
                $this->values->forget($key);
            }
        };
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => self::FIELD_MAP], $store);

        $this->readContactsToTheEnd($source);
        $this->assertSame(2, $store->writes, 'The first read keeps the size it settled at and its least.');
        $this->assertSame('6 in the last read, since the account was slow to answer more at once', $this->getDetail($source, 'Contacts read at a time'));

        $this->readContactsToTheEnd($source);
        $this->assertSame(2, $store->writes, 'A second read that settles at the same sizes writes nothing.');
        $this->assertSame('6 in the last read, since the account was slow to answer more at once', $this->getDetail($source, 'Contacts read at a time'));
    }

    /**
     * The first page of contacts has the same room as every later one: each call begins a budget of its
     * own, and its page is given what is left of it after the call's own wait.
     */
    public function test_the_first_page_of_contacts_has_the_same_room_as_the_rest(): void
    {
        $this->holdMany(40);
        $source = $this->source();
        $given = [];
        $cursor = null;
        do {
            $page = $source->fetch(new ImportRequest(ImportType::People, $cursor));
            $this->assertInstanceOf(ImportPage::class, $page);
            $given[] = end($this->account->secondsGiven);
            // The account is slow: the time one call took is not taken from the next.
            $this->clock->advance(20_000_000);
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        $pages = array_slice($given, 2);
        $this->assertCount(2, $pages, 'Forty-five contacts are two pages of 25.');
        foreach ($pages as $seconds) {
            $this->assertEqualsWithDelta(AccountApi::BUDGET_SECONDS, $seconds, AccountApi::CONTACT_LIST_GAP_MICROSECONDS / 1_000_000);
        }
        $this->assertSame($pages[0], $pages[1], 'The first page of contacts is given as long as the next.');
    }

    /**
     * A type it does not read is refused, and it says it reads what changed since a moment.
     */
    public function test_a_type_it_does_not_read_is_refused_and_it_says_it_reads_what_changed(): void
    {
        $type = $this->source()->fetch(new ImportRequest(ImportType::Lists));

        $this->assertInstanceOf(Refusal::class, $type);
        $this->assertSame(RefusalCode::InvalidArgument, $type->code);
        $this->assertContains(ImportSourceAbility::ReadsChangesSince, $this->abilities());
        $this->assertContains(ImportSourceAbility::ReadsOutlines, $this->abilities());
        $this->assertContains(ImportSourceAbility::ReadsEvents, $this->abilities());
    }

    /**
     * Given a moment, the contacts are counted and their ids listed by the filter on the day their profile
     * last changed, in the account's own time, and then read by id.
     */
    public function test_people_given_a_moment_are_counted_and_listed_by_the_day_their_profile_changed_and_read_by_id(): void
    {
        $this->account->hold(RecordedAccount::contact(190, 'Older', $this->clock->now()->modify('-10 days')));
        // Two in the morning in universal time is the evening before in the account's own time.
        $since = new \DateTimeImmutable($this->clock->now()->format('Y-m-d').' 02:00:00', new \DateTimeZone('UTC'));
        $day = $since->modify(RecordedAccount::UTC_OFFSET_MINUTES.' minutes')->format('Y-m-d');

        $people = $this->readAll($this->source(), ImportType::People, since: $since);

        $this->assertNotContains('190', array_map(static fn (ImportedRecord $record): string => $record->externalId, $people));
        $this->assertCount(self::CONTACTS, $people);
        $lists = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/contacts')));
        $filtered = array_values(array_filter($lists, static function (Request $request) use ($day): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['$filter'] ?? null) === "'Profile last updated' ge {$day}";
        }));
        $this->assertCount(2, $filtered, 'The count and the list of ids carry the one filter.');
        $this->assertStringContainsString('count', urldecode($filtered[0]->url()));
        $this->assertStringContainsString('idsOnly=true', $filtered[1]->url());
        $this->assertNotSame([], array_filter($lists, static fn (Request $request): bool => str_contains(urldecode($request->url()), 'Id in [')), 'The contacts are then read by id.');
    }

    /**
     * Given a moment, the invoices and payments are counted and listed from the day it falls on, and held
     * to their count.
     */
    public function test_documents_given_a_moment_are_counted_and_listed_from_its_day_and_held_to_the_count(): void
    {
        $today = $this->clock->now()->format('Y-m-d\T00:00:00');
        $this->account->holdInvoice(590, 102, $today, [['Value' => 9.0, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Fee', 'Taxes' => null]]);
        $since = $this->clock->now()->modify('-1 day');
        $day = $since->setTimezone(new \DateTimeZone('-05:00'))->format('Y-m-d');

        $invoices = $this->readAll($this->source(), ImportType::Invoices, outline: true, since: $since);

        $this->assertSame(['590'], array_map(static fn (ImportedRecord $record): string => $record->externalId, $invoices));
        $lists = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/invoices')));
        $this->assertNotSame([], $lists);
        foreach ($lists as $request) {
            $this->assertStringContainsString('StartDate='.$day, $request->url(), 'Every count and page of the list keeps to the day.');
        }
        $this->assertCount(2, array_filter($lists, static fn (Request $request): bool => str_contains(urldecode($request->url()), '$count=true')), 'It is counted before it is read and again after.');
    }

    /**
     * Given a moment, events and member groups are read whole, since the account narrows neither by one.
     */
    public function test_events_and_groups_given_a_moment_are_read_whole(): void
    {
        $since = $this->clock->now()->modify('-1 day');

        $events = $this->readAll($this->source(), ImportType::Events, outline: true, since: $since);
        $groups = $this->readAll($this->source(), ImportType::Groups, since: $since);

        $this->assertCount(self::EVENTS, $events);
        $this->assertCount(self::GROUPS, $groups);
    }

    /**
     * The source with both keys set, over the faked account, whose contact 101 is a member in force.
     */
    #[\Override]
    protected function rollWriter(): MembershipRollWriter
    {
        return $this->writer ??= $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'writeApiKey' => RecordedAccount::WRITE_KEY, 'fieldMap' => self::FIELD_MAP]);
    }

    /**
     * The member in force the writer's account holds.
     *
     * @return array{id: string, email: string, firstName: string, lastName: string}
     */
    #[\Override]
    protected function heldPerson(): array
    {
        return ['id' => '101', 'email' => 'contact-101@example.org', 'firstName' => 'Name1', 'lastName' => 'Sample'];
    }

    /**
     * Have the account's contact 101 renew automatically.
     */
    #[\Override]
    protected function heldRenewsAutomatically(): void
    {
        $this->account->renewsAutomatically(101);
    }

    /**
     * The account's level a person is added on.
     */
    #[\Override]
    protected function sourceLevel(): string
    {
        return (string) self::LEVEL;
    }

    /**
     * What the account shows of a contact now: whether its membership is switched on, and its renewal day.
     *
     * @param  string  $sourcePersonId  The contact's id.
     * @return ?array{inForce: bool, paidThrough: ?string}
     */
    #[\Override]
    protected function rollShows(string $sourcePersonId): ?array
    {
        $contact = $this->account->contactOf((int) $sourcePersonId);
        if ($contact === null) {
            return null;
        }
        $due = $this->account->fieldOf((int) $sourcePersonId, 'Renewal due');

        return ['inForce' => ($contact['MembershipEnabled'] ?? null) === true, 'paidThrough' => is_string($due) ? substr($due, 0, 10) : null];
    }

    /**
     * How many updates and contacts made reached the account.
     */
    #[\Override]
    protected function writesSent(): int
    {
        return count($this->account->writes());
    }

    /**
     * Have the account refuse every write as asked.
     */
    #[\Override]
    protected function refuseWrites(): void
    {
        $this->account->writeStatus = 400;
    }

    /**
     * Have the account be one that cannot be reached.
     */
    #[\Override]
    protected function cannotBeReached(): void
    {
        $this->account->unreachable = true;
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
            if (str_contains($record->externalId, $text) || str_contains(json_encode($record->fields, JSON_THROW_ON_ERROR), $text)) {
                return true;
            }
        }
        foreach ($answers as $result) {
            if ($result instanceof Refusal && (str_contains($result->message, $text) || str_contains($result->devMessage, $text) || str_contains(json_encode($result->fields, JSON_THROW_ON_ERROR), $text))) {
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
     * Every record of a type, read to its end, in order.
     *
     * @param  ImportSourceInterface  $source  The source.
     * @param  ImportType  $type  The type.
     * @param  bool  $outline  Whether invoices and payments are read in outline.
     * @param  ?list<string>  $onlyPeople  The only people whose records are read; null for every record.
     * @param  ?\DateTimeImmutable  $since  The moment every page is asked for changes since; null for every record.
     * @return list<ImportedRecord>
     */
    private function readAll(ImportSourceInterface $source, ImportType $type, bool $outline = false, ?array $onlyPeople = null, ?\DateTimeImmutable $since = null): array
    {
        $records = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $source->fetch(new ImportRequest($type, $cursor, $since, 100, $cursor === null ? $onlyPeople : null, $outline));
            $this->assertInstanceOf(ImportPage::class, $page, $page instanceof Refusal ? $page->message.' '.$page->devMessage : '');
            foreach ($page->records as $record) {
                $records[] = $record;
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < 10_000);

        $unique = [];
        foreach ($records as $record) {
            $unique[$record->externalId] ??= $record;
        }

        return array_values($unique);
    }

    /**
     * The one record read with a source's id.
     *
     * @param  list<ImportedRecord>  $records  The records read.
     * @param  string  $externalId  The source's id.
     */
    private function recordOf(array $records, string $externalId): ImportedRecord
    {
        $found = array_values(array_filter($records, static fn (ImportedRecord $record): bool => $record->externalId === $externalId));
        $this->assertCount(1, $found, "Record {$externalId} is read once.");

        return $found[0];
    }

    /**
     * Hold more contacts that never had a level, with ids from 1001.
     *
     * @param  int  $count  How many.
     */
    private function holdMany(int $count): void
    {
        for ($id = 1001; $id <= 1000 + $count; $id++) {
            $this->account->hold(RecordedAccount::contact($id, "Many{$id}", $this->clock->now()));
        }
    }

    /**
     * The ids of the people read, to the end of the contacts, a call at a time.
     *
     * @param  ImportSourceInterface  $source  The source.
     * @return list<string>
     */
    private function readContactsToTheEnd(ImportSourceInterface $source): array
    {
        $read = [];
        $cursor = null;
        $calls = 0;
        do {
            $page = $source->fetch(new ImportRequest(ImportType::People, $cursor));
            $this->assertInstanceOf(ImportPage::class, $page, $page instanceof Refusal ? $page->message : '');
            $read = [...$read, ...array_map(static fn (ImportedRecord $record): string => $record->externalId, $page->records)];
            $cursor = $page->nextCursor;
            $calls++;
        } while ($cursor !== null && $calls < 200);

        return $read;
    }

    /**
     * Every request for a page of contacts by id, in order.
     *
     * @return list<Request>
     */
    private function contactPages(): array
    {
        return array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_contains(urldecode($request->url()), '$filter=Id in')));
    }

    /**
     * How many contacts a request asks for by id; 0 for any other request.
     *
     * @param  Request  $request  The request.
     */
    private function askedFor(Request $request): int
    {
        return preg_match('/\$filter=Id in \[([\d,]+)\]/', urldecode($request->url()), $match) === 1 ? count(explode(',', $match[1])) : 0;
    }

    /**
     * The value of one of the lines the source gives of itself.
     *
     * @param  WildApricotImportSource  $source  The source.
     * @param  string  $label  The line's label.
     */
    private function getDetail(WildApricotImportSource $source, string $label): string
    {
        $found = array_values(array_filter($source->details(), static fn (PluginDetail $fact): bool => $fact->label === $label));
        $this->assertCount(1, $found);

        return $found[0]->value;
    }

    /**
     * The source over the faked account, with some settings.
     *
     * @param  array<string, string|int|float|bool>  $settings  Its settings.
     * @param  PluginStore  $store  Its own store.
     */
    private function sourceWith(array $settings, PluginStore $store = new MemoryPluginStore): WildApricotImportSource
    {
        return new WildApricotImportSource(
            new PluginContext('WildApricot', new PluginSettings($settings), $store),
            new AccountApi($this->account->http, $this->clock, new RecordedPause($this->clock)),
        );
    }
}
