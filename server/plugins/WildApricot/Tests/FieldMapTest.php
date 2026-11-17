<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Support\Imports\ImportFields;
use PHPUnit\Framework\TestCase;
use Plugins\WildApricot\FieldMap;

/**
 * The field map is data the plugin reads, never code (docs/design.md MIG-21): it takes the forms it
 * documents, refuses what it cannot read, and finds a value in a contact by property, by path or by field
 * value.
 */
final class FieldMapTest extends TestCase
{
    /**
     * The map of the plugin test reads and finds values by property path and field.
     */
    public function test_the_map_of_the_plugin_test_reads_and_finds_values_by_property_path_and_field(): void
    {
        $map = FieldMap::read(WildApricotImportSourceTest::FIELD_MAP);
        $this->assertInstanceOf(FieldMap::class, $map);
        $since = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify('-1200 days');
        $contact = [
            'Id' => 3,
            'FirstName' => 'Umber',
            'LastName' => '',
            'Email' => 'uma@example.org',
            'Status' => 'Lapsed',
            'MembershipEnabled' => true,
            'MemberRenewalType' => 'Manual',
            'MembershipLevel' => ['Id' => 12, 'Name' => 'Level 12'],
            'FieldValues' => [
                ['FieldName' => 'Member role', 'SystemCode' => 'MemberRole', 'Value' => 'Bundle member'],
                ['FieldName' => 'Other', 'SystemCode' => 'MemberSince', 'Value' => $since->format('Y-m-d\\T00:00:00-05:00')],
            ],
        ];

        $this->assertSame([
            ImportFields::NAME => 'Umber',
            ImportFields::EMAIL => 'uma@example.org',
            ImportFields::HOUSEHOLD_PAYER => false,
        ], $map->person($contact), 'A field the contact does not carry is not given.');
        $this->assertSame([
            ImportFields::PLAN_REFERENCE => '12',
            ImportFields::IN_FORCE => true,
            ImportFields::RENEWS_AUTOMATICALLY => false,
            ImportFields::STANDING => 'lapsed',
        ], $map->membership($contact), 'A last paid day the contact does not carry is left out, never read as no end; Member since is found by its system code only where named so.');
        $contact['FieldValues'][] = ['FieldName' => 'Renewal due', 'SystemCode' => 'RenewalDue', 'Value' => null];
        $contact['FieldValues'][] = ['FieldName' => 'Member since', 'SystemCode' => 'MemberSince', 'Value' => $since->format('Y-m-d\\T00:00:00-05:00')];
        $this->assertArrayHasKey(ImportFields::PAID_THROUGH, $map->membership($contact) ?? [], 'One it carries empty is given, as empty.');
        $this->assertNull(($map->membership($contact) ?? [])[ImportFields::PAID_THROUGH]);
        $this->assertSame($since->format('Y-m-d'), ($map->membership($contact) ?? [])[ImportFields::MEMBER_SINCE], 'A day is its date alone.');
        $this->assertNull($map->membership(['Id' => 4, 'FirstName' => 'Vale']), 'A contact with no level holds no membership.');
    }

    /**
     * A name that is neither a documented property of a contact nor one of the account's fields is found,
     * however it is spelled, and a dotted path is judged by its first step.
     */
    public function test_a_name_the_account_has_no_field_for_is_named(): void
    {
        $map = FieldMap::read('{"people": {"name": ["FirstName", "LastName"], "email": "Emial"}, "memberships": {"planRef": "MembershipLevel.Id", "paidThrough": "Renewal dew", "memberSince": "Member since"}}');
        $this->assertInstanceOf(FieldMap::class, $map);

        $this->assertSame(['Emial', 'Renewal dew'], $map->unknownNames(['Member since', 'Renewal due']));
        $surveyed = FieldMap::read(WildApricotImportSourceTest::FIELD_MAP);
        $this->assertInstanceOf(FieldMap::class, $surveyed);
        $this->assertSame([], $surveyed->unknownNames([...array_keys(RecordedAccount::FIELDS), ...array_values(RecordedAccount::FIELDS)]));
    }

    /**
     * The card's digits come only from the one shape, on a payment through a payment company, and a
     * matched shape gives the value whole or nothing.
     */
    public function test_a_cards_digits_come_from_the_one_shape_alone(): void
    {
        $map = FieldMap::read(WildApricotImportSourceTest::FIELD_MAP);
        $this->assertInstanceOf(FieldMap::class, $map);
        $payment = static fn (string $tender, string $text): array => ['Value' => 5.0, 'DocumentDate' => '2030-01-01T00:00:00+00:00', 'Contact' => ['Id' => 1], 'Tender' => ['Name' => $tender], 'PaymentMethodID' => $text, 'Type' => 'InvoicePayment'];

        $this->assertSame('4242', ($map->payment($payment('Credit card', 'Amex Card ending with *4242'), []) ?? [])[ImportFields::CARD_LAST_DIGITS] ?? null);
        foreach (['4242', ' card ending with *4242', 'Visa card ending with 4242', 'Visa card ending with *4242 and more', "Visa card ending with *4242\n", 'Visa  card ending with *4242'] as $text) {
            $this->assertArrayNotHasKey(ImportFields::CARD_LAST_DIGITS, $map->payment($payment('Credit card', $text), []) ?? []);
        }
        $this->assertArrayNotHasKey(ImportFields::CARD_LAST_DIGITS, $map->payment($payment('Check', 'Visa card ending with *4242'), []) ?? [], 'A check\'s number is no card\'s digits.');
    }

    /**
     * The map of the plugin test gives a subscription's id only where the whole value has its shape, and
     * the payer's email address beside it as the account holds it.
     */
    public function test_a_subscriptions_id_is_given_only_in_its_shape_with_the_payers_email(): void
    {
        $map = FieldMap::read(WildApricotImportSourceTest::FIELD_MAP);
        $this->assertInstanceOf(FieldMap::class, $map);
        $contact = static fn (string $id): array => ['Id' => 5, 'FirstName' => 'Wren', 'LastName' => 'Sample', 'FieldValues' => [
            ['FieldName' => 'Paypal Subscription ID', 'SystemCode' => 'custom-30000003', 'Value' => $id],
            ['FieldName' => 'Paypal Email', 'SystemCode' => 'custom-30000004', 'Value' => 'wren-payer@example.org'],
        ]];

        $given = $map->person($contact('I-SAMPLE0WREN2'));
        $this->assertSame('I-SAMPLE0WREN2', $given[ImportFields::SUBSCRIPTION_REFERENCE] ?? null);
        $this->assertSame('wren-payer@example.org', $given[ImportFields::SUBSCRIPTION_PAYER_EMAIL] ?? null);
        foreach (['I-SAMPLE0WREN', 'I-SAMPLE0WREN23', 'I-sample0wren2', 'B-SAMPLE0WREN2'] as $other) {
            $this->assertArrayNotHasKey(ImportFields::SUBSCRIPTION_REFERENCE, $map->person($contact($other)), "{$other} has not the id's shape, and is not given.");
        }
    }

    /**
     * A map that reads no memberships gives none.
     */
    public function test_a_map_that_reads_no_memberships_gives_none(): void
    {
        $map = FieldMap::read('{"people": {"name": "DisplayName"}}');

        $this->assertInstanceOf(FieldMap::class, $map);
        $this->assertNull($map->membership(['MembershipLevel' => ['Id' => 1]]));
        $this->assertSame([ImportFields::NAME => 'Sample, Wren'], $map->person(['DisplayName' => 'Sample, Wren']));
    }

    /**
     * A map it cannot read is refused saying why.
     */
    public function test_a_map_it_cannot_read_is_refused_saying_why(): void
    {
        $cases = [
            [null, 'The field map, which says which of the account\'s fields give each of the import\'s, is not set, so nothing is read. It is set once the account\'s fields have been surveyed.'],
            ['{"people": ["Name"]}', 'The field map\'s people is not an object of the import\'s fields.'],
            ['{"people": {"name": "N"}, "events": {}}', 'The field map is an object of people and, where each is read, memberships, invoices with invoiceLines, and payments.'],
            ['{"people": {"name": "N"}, "invoices": {"raisedOn": "DocumentDate"}, "invoiceLines": {"words": "Notes", "amount": "Value"}}', 'The field map does not say where the person who pays an invoice comes from.'],
            ['{"people": {"name": "N"}, "invoices": {"personRef": "Contact.Id"}, "invoiceLines": {"words": "Notes"}}', 'The field map does not say where the words and the amount of an invoice\'s line come from.'],
            ['{"people": {"name": "N"}, "payments": {"personRef": "Contact.Id", "amount": "Value"}}', 'The field map does not say where a payment\'s person, amount, day and way of paying come from.'],
            ['{"people": {"name": "N"}, "payments": {"personRef": "Contact.Id", "cardNumber": "Card"}}', 'The field map\'s payments names cardNumber, which the import does not take.'],
            ['{"people": {"email": "Email"}}', 'The field map does not say where a person\'s name comes from.'],
            ['{"people": {"name": "N"}, "memberships": {"paidThrough": "S"}}', 'The field map does not say where a membership\'s plan comes from.'],
            ['{"people": {"name": "N"}, "memberships": {"planRef": "P", "startsOn": "Member since"}}', 'The field map\'s memberships names startsOn, which this account has no source for. The account gives no first day of a membership\'s present term: its first day joined is memberSince.'],
            ['{"people": {"name": "N"}, "invoices": {"personRef": "Contact.Id"}, "invoiceLines": {"words": "Notes", "amount": "Value", "termEndsOn": "Notes"}}', 'The field map\'s invoiceLines names termEndsOn, which this account has no source for. The account gives no day of a line\'s term, and none is read out of its words.'],
            ['{"people": {"name": "N", "chatAccount": {"from": "slackid", "matches": "(unclosed"}}}', 'The field map\'s people says where chatAccount comes from in a way it cannot read.'],
            ['{"people": {"name": "N"}, "payments": {"personRef": "Contact.Id", "amount": "Value", "receivedOn": "DocumentDate", "paymentMethod": "Tender.Name", "note": "Comment"}}', 'The field map\'s payments reads Comment for note, which is an admin\'s own note at the account and is never shown to the person it is about, so it is never read.'],
            ['{"people": {"name": "N", "personRef": "Id"}}', 'The field map\'s people names personRef, which the import does not take.'],
            ['{"people": {"name": {"from": "N"}}}', 'The field map\'s people says where name comes from in a way it cannot read.'],
            ['{"people": {"name": "N"}, "memberships": {"planRef": "P", "standing": {"from": "S", "values": ["good"]}}}', 'The field map\'s memberships says where standing comes from in a way it cannot read.'],
        ];

        foreach ($cases as [$json, $why]) {
            $this->assertSame($why, FieldMap::read($json));
        }
    }

    /**
     * A value the map turns an account's value into that the import's catalogue does not hold is refused
     * by name, as a map saved before a way of paying was renamed still turns card payments into the
     * old name, so a run reads nothing and no record becomes a problem one at a time.
     */
    public function test_a_value_the_import_does_not_hold_is_refused_naming_it(): void
    {
        $payments = '"payments": {"personRef": "Contact.Id", "amount": "Value", "receivedOn": "DocumentDate", "paymentMethod": {"from": "Tender.Name", "values": {"Check": "check", "Credit card": "card"}}}';
        $cases = [
            ['{"people": {"name": "N"}, '.$payments.'}', 'The field map\'s payments turns Credit card into the paymentMethod card, which the import does not know: it knows plugin, cash, check, transfer.'],
            ['{"people": {"name": "N"}, "memberships": {"planRef": "P", "standing": {"from": "S", "values": {"Active": "good", "Gone": "expired"}}}}', 'The field map\'s memberships turns Gone into the standing expired, which the import does not know: it knows pending, good, grace, lapsed, suspended, ended.'],
            ['{"people": {"name": "N"}, "invoices": {"personRef": "Contact.Id", "invoiceType": {"from": "OrderType", "values": {"Renewal": "renewing"}}}, "invoiceLines": {"words": "Notes", "amount": "Value"}}', 'The field map\'s invoices turns Renewal into the invoiceType renewing, which the import does not know: it knows renewal, joining, checkout, planChange, byHand, registration.'],
            ['{"people": {"name": "N"}, "invoices": {"personRef": "Contact.Id"}, "invoiceLines": {"words": "Notes", "amount": "Value", "type": {"from": "OrderDetailType", "values": {"MemberLevel": "term"}}}}', 'The field map\'s invoiceLines turns MemberLevel into the type term, which the import does not know: it knows membershipTerm, serviceTerm, classSeat, materialsFee, noShowFee, donation, fee, planChangeCredit, planChangeCharge.'],
        ];

        foreach ($cases as [$json, $why]) {
            $this->assertSame($why, FieldMap::read($json));
        }
        $this->assertInstanceOf(FieldMap::class, FieldMap::read(str_replace('"card"', '"plugin"', $cases[0][0])), 'The way of paying the catalogue holds reads.');
        $this->assertInstanceOf(FieldMap::class, FieldMap::read('{"people": {"name": "N"}, "payments": {"personRef": "Contact.Id", "amount": "Value", "receivedOn": "DocumentDate", "paymentMethod": "Tender.Name", "paymentType": {"from": "Type", "values": {"DonationPayment": "donation", "Other": "anything"}}}}'), 'A value taken as it is, and a field of no catalogue, are not held to one.');
    }
}
