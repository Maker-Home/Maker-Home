<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\PluginActionCall;
use App\Contracts\Capabilities\PluginActionDone;
use App\Contracts\Capabilities\PluginActions;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginFacts;
use App\Contracts\Capabilities\PluginPage;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\PluginStore;
use App\Contracts\Capabilities\PluginTable;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\PluginTone;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\AccountLists;
use Plugins\WildApricot\WildApricotImportSource;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The plugin describes its page from its settings and its store alone, and its one action reads the
 * account's lists by the key that reads and keeps them to show there (INT-6, MIG-3).
 */
final class WildApricotPageTest extends TestCase
{
    private RecordedAccount $account;

    private SteppingClock $clock;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->account = new RecordedAccount;
        $this->account->uncodedFields = ['Locker number'];
        $this->account->holdGroup(301, 'Woodshop', 'Members cleared for the woodshop.');
        $this->account->holdGroup(302, 'Laser');
        $this->account->holdLevel(7, 'Sample level');
        $this->account->holdLevel(8, 'Sample family level', ['Type' => 'Bundle', 'BundleMembersLimit' => 4, 'MembershipFee' => 600.0, 'Description' => 'For a household.', 'RenewalPeriod' => ['Kind' => 'EveryNYears', 'StartFromJoinDate' => false, 'ApplicationReview' => ['AdminApprovalRequired' => true]]]);
    }

    public function test_the_manifest_declares_its_page_and_the_class_describes_one(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'WildApricot');

        $this->assertContains(PluginOwnAbility::DescribesPage, $manifest->abilities);
        $this->assertContains(PluginPage::class, class_implements(WildApricotImportSource::class));
    }

    public function test_with_no_settings_the_page_has_its_six_sections_empty_and_the_action_off(): void
    {
        $sections = $this->sourceWith([])->sections();

        $this->assertSame(['fieldMap', 'accountLists', 'accountActions', 'contactFields', 'memberGroups', 'membershipLevels'], array_map(static fn (object $section): string => $section->key, $sections));
        $this->assertSame([PluginTable::class, PluginFacts::class, PluginActions::class, PluginTable::class, PluginTable::class, PluginTable::class], array_map(static fn (object $section): string => $section::class, $sections));
        foreach ([$sections[0], $sections[3], $sections[4], $sections[5]] as $table) {
            $this->assertInstanceOf(PluginTable::class, $table);
            $this->assertSame([], $table->rows, "{$table->key} has no rows.");
        }
        $this->assertInstanceOf(PluginFacts::class, $sections[1]);
        $this->assertSame('Read', $sections[1]->facts[0]->label);
        $this->assertSame(AccountLists::NOT_YET, $sections[1]->facts[0]->value);
        $this->assertNull($sections[1]->facts[0]->at);
        $this->assertInstanceOf(PluginActions::class, $sections[2]);
        $action = $sections[2]->actions[0];
        $this->assertSame(['readAccountLists', 'Read the account\'s lists', Permission::SystemPluginSettingEdit, false, 'No API key is set.', null, null], [$action->key, $action->label, $action->permission, $action->enabled, $action->disabledReason, $action->confirm, $action->opens]);
    }

    public function test_the_field_map_is_a_row_an_entry_in_its_order_saying_how_each_reads(): void
    {
        $table = $this->table($this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP])->sections(), 'fieldMap');

        $this->assertCount(31, $table->rows);
        $this->assertSame(['people', 'name'], [$table->rows[0]->cells['section']->text, $table->rows[0]->cells['field']->text]);
        $this->assertSame(['people', 'groups'], [$table->rows[8]->cells['section']->text, $table->rows[8]->cells['field']->text], 'groups follows the other entries of people.');
        $this->assertSame(['payments', 'paymentType'], [$table->rows[30]->cells['section']->text, $table->rows[30]->cells['field']->text]);
        $name = $this->row($table, 'people', 'name');
        $this->assertSame(['FirstName, LastName', 'As they are'], [$name->cells['readsFrom']->text, $name->cells['how']->text]);
        $this->assertSame('As it is', $this->row($table, 'people', 'email')->cells['how']->text);
        $this->assertSame('Yes where it is "Automatic"; no where it is "Manual"', $this->row($table, 'memberships', 'renewsAutomatically')->cells['how']->text);
        $this->assertSame('Yes where it is "Bundle Administrator"', $this->row($table, 'people', 'householdPayer')->cells['how']->text);
        $this->assertSame('Only where the whole of it has the shape ^U[A-Z0-9]{8,10}$', $this->row($table, 'people', 'chatAccount')->cells['how']->text);
        $this->assertSame('Active: good, PendingRenewal: grace, Lapsed: lapsed, PendingNew: pending, PendingUpgrade: good', $this->row($table, 'memberships', 'status')->cells['how']->text);
        $email = $this->row($table, 'people', 'email')->cells['atAccount'];
        $this->assertSame(['At the account', PluginTone::Good], [$email->text, $email->tone], 'Email is a documented property of a contact.');
        $phone = $this->row($table, 'people', 'phone')->cells['atAccount'];
        $this->assertSame(['Not checked yet', null], [$phone->text, $phone->tone], 'Phone is a field name, and no lists are kept.');
    }

    public function test_the_page_asks_nothing_of_the_account(): void
    {
        $store = new MemoryPluginStore;
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP], $store);
        $this->assertInstanceOf(PluginActionDone::class, $source->invoke(new PluginActionCall('readAccountLists')));
        $made = count($this->account->requests());
        $this->assertGreaterThan(0, $made);

        $source->sections();

        $this->assertCount($made, $this->account->requests());
    }

    public function test_reading_the_lists_makes_only_reads_and_keeps_them_in_one_key(): void
    {
        $store = new MemoryPluginStore;

        $done = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'writeApiKey' => RecordedAccount::WRITE_KEY], $store)->invoke(new PluginActionCall('readAccountLists'));

        $this->assertInstanceOf(PluginActionDone::class, $done);
        $fields = count(RecordedAccount::FIELDS) + 1;
        $this->assertSame("Read {$fields} contact fields, 2 member groups and 2 membership levels from account ".RecordedAccount::ACCOUNT_ID.'.', $done->message);
        $requests = $this->account->requests();
        $this->assertSame('POST '.AccountApi::TOKEN_URL, $requests[0]->method().' '.$requests[0]->url(), 'A token first.');
        $account = '/v2.3/accounts/'.RecordedAccount::ACCOUNT_ID;
        $paths = array_map(static fn (Request $request): string => $request->method().' '.parse_url($request->url(), PHP_URL_PATH), array_slice($requests, 1));
        $this->assertSame(['GET '.$account.'/contactfields', 'GET '.$account.'/membergroups', 'GET '.$account.'/membershiplevels', 'GET '.$account.'/membershiplevels', 'GET '.$account], $paths, 'The fields, the groups, the levels counted and listed, and the account.');
        $this->assertSame(1, $this->account->tokensIssued);
        $this->assertSame(0, $this->account->writeTokensIssued, 'The key that writes is never used.');
        $kept = $store->get(AccountLists::KEY);
        $this->assertIsArray($kept);
        $this->assertSame($this->clock->now()->format(\DateTimeInterface::ATOM), $kept['readAt']);
        $this->assertSame([RecordedAccount::ACCOUNT_ID, 'USD'], [$kept['account'], $kept['currency']]);
        $this->assertSame('First name', $kept['contactFields']['FirstName']);
        $this->assertSame([[301, 'Woodshop', 'Members cleared for the woodshop.'], [302, 'Laser', '']], $kept['memberGroups']);
        $this->assertSame([7, 8], array_column($kept['membershipLevels'], 'id'));
    }

    public function test_after_a_read_the_tables_show_the_lists_and_the_map_is_checked_against_them(): void
    {
        $store = new MemoryPluginStore;
        $mistyped = str_replace('"phone": "Phone"', '"phone": "Mobile phone"', WildApricotImportSourceTest::FIELD_MAP);
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => $mistyped], $store);
        $source->invoke(new PluginActionCall('readAccountLists'));

        $sections = $source->sections();

        $fields = $this->table($sections, 'contactFields');
        $first = $this->rowWhere($fields, 'name', 'First name');
        $this->assertSame('FirstName', $first->cells['systemCode']->text);
        $this->assertArrayNotHasKey('systemCode', $this->rowWhere($fields, 'name', 'Locker number')->cells, 'A field with no system code leaves the cell out.');
        $groups = $this->table($sections, 'memberGroups');
        $this->assertSame(['301', 'Woodshop', 'Members cleared for the woodshop.'], [$groups->rows[0]->cells['id']->text, $groups->rows[0]->cells['name']->text, $groups->rows[0]->cells['description']->text]);
        $this->assertArrayNotHasKey('description', $groups->rows[1]->cells);
        $levels = $this->table($sections, 'membershipLevels');
        $monthly = $levels->rows[0]->cells;
        $this->assertSame([5000, 'USD', 'monthly', true, 1, false], [$monthly['fee']->money?->amount, $monthly['fee']->money?->currency, $monthly['term']->text, $monthly['renewsFromJoin']->boolean, $monthly['peopleCovered']->number, $monthly['needsApproval']->boolean]);
        $family = $levels->rows[1]->cells;
        $this->assertSame([60000, 'yearly, assumed', false, 4, true, 'For a household.'], [$family['fee']->money?->amount, $family['term']->text, $family['renewsFromJoin']->boolean, $family['peopleCovered']->number, $family['needsApproval']->boolean, $family['description']->text]);
        $read = $sections[1];
        $this->assertInstanceOf(PluginFacts::class, $read);
        $this->assertSame((count(RecordedAccount::FIELDS) + 1).' contact fields, 2 member groups and 2 membership levels', $read->facts[0]->value);
        $this->assertSame($this->clock->now()->format(\DateTimeInterface::ATOM), $read->facts[0]->at?->format(\DateTimeInterface::ATOM));
        $map = $this->table($sections, 'fieldMap');
        $this->assertSame('At the account', $this->row($map, 'people', 'householdRef')->cells['atAccount']->text, 'Bundle ID is one of the account\'s fields.');
        $phone = $this->row($map, 'people', 'phone')->cells['atAccount'];
        $this->assertSame(['Not at the account', PluginTone::Fault], [$phone->text, $phone->tone]);
    }

    public function test_without_a_key_the_read_is_refused_and_so_is_an_action_it_does_not_offer(): void
    {
        $store = new MemoryPluginStore;
        $source = $this->sourceWith([], $store);

        $refused = $source->invoke(new PluginActionCall('readAccountLists'));
        $other = $source->invoke(new PluginActionCall('deleteEverything'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::ActionRefused, 'No API key is set.'], [$refused->code, $refused->message]);
        $this->assertNull($store->get(AccountLists::KEY));
        $this->assertSame([], $this->account->requests());
        $this->assertInstanceOf(Refusal::class, $other);
        $this->assertSame([RefusalCode::ActionRefused, 'This plugin offers no such action.'], [$other->code, $other->message]);
    }

    public function test_a_refusal_of_the_account_is_passed_on_and_nothing_is_kept(): void
    {
        $store = new MemoryPluginStore;
        $this->account->beforeAnswer = function (Request $request): void {
            if (str_contains($request->url(), '/membershiplevels?') && str_contains($request->url(), 'count')) {
                // A level added between the count and the list, so the list is not whole.
                $this->account->holdLevel(9, 'Sample added level');
            }
        };

        $refused = $this->sourceWith(['apiKey' => RecordedAccount::KEY], $store)->invoke(new PluginActionCall('readAccountLists'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
        $this->assertStringContainsString('membership levels', $refused->message);
        $this->assertNull($store->get(AccountLists::KEY));
    }

    public function test_more_groups_than_a_table_holds_are_kept_and_shown_to_the_most_with_more_said(): void
    {
        for ($id = 1; $id <= PluginTable::MOST_ROWS; $id++) {
            $this->account->holdGroup(1000 + $id, "Sample group {$id}");
        }
        $store = new MemoryPluginStore;
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY], $store);

        $source->invoke(new PluginActionCall('readAccountLists'));

        $groups = $this->table($source->sections(), 'memberGroups');
        $this->assertCount(PluginTable::MOST_ROWS, $groups->rows);
        $this->assertTrue($groups->hasMore);
        $kept = $store->get(AccountLists::KEY);
        $this->assertIsArray($kept);
        $this->assertCount(PluginTable::MOST_ROWS, $kept['memberGroups']);
    }

    /**
     * A table of the page, by its key.
     *
     * @param  list<object>  $sections  The page's sections.
     * @param  string  $key  The table's key.
     */
    private function table(array $sections, string $key): PluginTable
    {
        $found = array_values(array_filter($sections, static fn (object $section): bool => $section instanceof PluginTable && $section->key === $key));
        $this->assertCount(1, $found);

        return $found[0];
    }

    /**
     * The row of the field map of an entry.
     *
     * @param  PluginTable  $table  The field map.
     * @param  string  $section  The entry's section.
     * @param  string  $field  The entry's field.
     */
    private function row(PluginTable $table, string $section, string $field): PluginRow
    {
        $found = array_values(array_filter($table->rows, static fn (PluginRow $row): bool => $row->cells['section']->text === $section && $row->cells['field']->text === $field));
        $this->assertCount(1, $found);

        return $found[0];
    }

    /**
     * The row of a table whose cell of a column holds a text.
     *
     * @param  PluginTable  $table  The table.
     * @param  string  $column  The column's key.
     * @param  string  $text  The text.
     */
    private function rowWhere(PluginTable $table, string $column, string $text): PluginRow
    {
        $found = array_values(array_filter($table->rows, static fn (PluginRow $row): bool => ($row->cells[$column] ?? null)?->text === $text));
        $this->assertCount(1, $found);

        return $found[0];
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
