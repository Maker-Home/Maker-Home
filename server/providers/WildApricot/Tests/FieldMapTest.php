<?php

declare(strict_types=1);

namespace Providers\WildApricot\Tests;

use App\Support\Imports\ImportFields;
use PHPUnit\Framework\TestCase;
use Providers\WildApricot\FieldMap;

/**
 * The field map is data the provider reads, never code (docs/design.md MIG-21): it takes the forms it
 * documents, refuses what it cannot read, and finds a value in a contact by property, by path or by field
 * value.
 */
final class FieldMapTest extends TestCase
{
    /**
     * The map of the provider test reads and finds values by property path and field.
     */
    public function test_the_map_of_the_provider_test_reads_and_finds_values_by_property_path_and_field(): void
    {
        $map = FieldMap::read(WildApricotImportSourceTest::FIELD_MAP);
        $this->assertInstanceOf(FieldMap::class, $map);
        $born = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify('-12000 days');
        $contact = [
            'Id' => 3,
            'FirstName' => 'Umber',
            'LastName' => '',
            'Email' => 'uma@example.org',
            'Status' => 'Lapsed',
            'MembershipLevel' => ['Id' => 12, 'Name' => 'Level 12'],
            'FieldValues' => [
                ['FieldName' => 'Bundle role', 'SystemCode' => 'custom-1', 'Value' => ['Id' => 1, 'Label' => 'Member']],
                ['FieldName' => 'Other', 'SystemCode' => 'Birthday', 'Value' => $born->format('Y-m-d\\T00:00:00')],
            ],
        ];

        $this->assertSame([
            ImportFields::NAME => 'Umber',
            ImportFields::EMAIL => 'uma@example.org',
            ImportFields::DATE_OF_BIRTH => $born->format('Y-m-d'),
            ImportFields::HOUSEHOLD_PAYER => false,
        ], $map->person($contact), 'A field is found by its system code too, a day is its date alone, and a field the contact does not carry is not given.');
        $this->assertSame([
            ImportFields::PLAN_REFERENCE => '12',
            ImportFields::STANDING => 'lapsed',
        ], $map->membership($contact), 'A last paid day the contact does not carry is left out, never read as no end.');
        $contact['FieldValues'][] = ['FieldName' => 'Renewal due', 'SystemCode' => 'custom-2', 'Value' => null];
        $this->assertArrayHasKey(ImportFields::PAID_THROUGH, $map->membership($contact) ?? [], 'One it carries empty is given, as empty.');
        $this->assertNull(($map->membership($contact) ?? [])[ImportFields::PAID_THROUGH]);
        $this->assertNull($map->membership(['Id' => 4, 'FirstName' => 'Vale']), 'A contact with no plan holds no membership.');
    }

    /**
     * A name that is neither a documented property of a contact nor one of the account's fields is found,
     * however it is spelled, and a dotted path is judged by its first step.
     */
    public function test_a_name_the_account_has_no_field_for_is_named(): void
    {
        $map = FieldMap::read('{"people": {"name": ["FirstName", "LastName"], "email": "Emial"}, "memberships": {"planRef": "MembershipLevel.Id", "paidThrough": "Renewal dew", "startsOn": "Member since"}}');
        $this->assertInstanceOf(FieldMap::class, $map);

        $this->assertSame(['Emial', 'Renewal dew'], $map->unknownNames(['Member since', 'Renewal due']));
        $this->assertSame([], FieldMap::read(WildApricotImportSourceTest::FIELD_MAP) instanceof FieldMap ? (FieldMap::read(WildApricotImportSourceTest::FIELD_MAP))->unknownNames(RecordedAccount::FIELDS) : ['unread']);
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
            ['{"people": {"name": "N"}, "memberships": {"startsOn": "S"}}', 'The field map does not say where a membership\'s plan comes from.'],
            ['{"people": {"name": "N", "personRef": "Id"}}', 'The field map\'s people names personRef, which the import does not take.'],
            ['{"people": {"name": {"from": "N"}}}', 'The field map\'s people says where name comes from in a way it cannot read.'],
            ['{"people": {"name": "N"}, "memberships": {"planRef": "P", "standing": {"from": "S", "values": ["good"]}}}', 'The field map\'s memberships says where standing comes from in a way it cannot read.'],
        ];

        foreach ($cases as [$json, $why]) {
            $this->assertSame($why, FieldMap::read($json));
        }
    }
}
