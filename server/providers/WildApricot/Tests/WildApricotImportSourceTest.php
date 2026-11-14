<?php

declare(strict_types=1);

namespace Providers\WildApricot\Tests;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSource;
use App\Contracts\Capabilities\ProviderContext;
use App\Contracts\Capabilities\ProviderSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportKind;
use App\Enums\Integrations\ImportSourceAbility;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\ProviderManifest;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use Providers\WildApricot\AccountApi;
use Providers\WildApricot\WildApricotImportSource;
use Tests\Support\Integrations\Conformance\ImportSourceConformance;
use Tests\Support\Integrations\MemoryProviderStore;

/**
 * The mirror's source passes the `importSource` conformance suite against the account's API faked from
 * the shapes its documentation gives (docs/design.md INT-5, MIG-2), reads a contact as a person and the
 * membership it holds as a membership by the field map, and reads nothing at all while the map is not
 * set or cannot be read, nor without a key.
 */
final class WildApricotImportSourceTest extends ImportSourceConformance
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
          }
        }
        JSON;

    /** How many contacts the account holds, and how many of them are members. */
    private const int CONTACTS = 5;

    private const int MEMBERS = 3;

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
    }

    /**
     * The source over the faked account, with its map and key set.
     */
    #[\Override]
    protected function source(): ImportSource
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
        $manifest = ProviderManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'WildApricot');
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
        return $kind === ImportKind::People ? self::CONTACTS : self::MEMBERS;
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
            new ProviderContext('WildApricot', new ProviderSettings($settings), new MemoryProviderStore),
            new AccountApi($this->account->http, $this->clock, new RecordedPause($this->clock)),
        );
    }
}
