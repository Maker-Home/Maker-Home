<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\PluginActionCall;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginPage;
use App\Contracts\Capabilities\PluginRow;
use App\Contracts\Capabilities\PluginSettings;
use App\Contracts\Capabilities\PluginStore;
use App\Contracts\Capabilities\PluginTable;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginOwnAbility;
use App\Enums\Integrations\PluginTone;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\PluginManifest;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\WildApricotImportSource;
use Tests\Support\Integrations\MemoryPluginStore;

/**
 * The plugin describes its page from its settings alone: a table of every field of the import its field
 * map covers, saying whether the map gives it (INT-6, MIG-3).
 */
final class WildApricotPageTest extends TestCase
{
    /** The fields a map of their section is refused without, as section and field. */
    private const array REQUIRED = [['people', 'name'], ['memberships', 'planRef'], ['invoices', 'personRef'], ['invoiceLines', 'words'], ['invoiceLines', 'amount'], ['payments', 'personRef'], ['payments', 'amount'], ['payments', 'receivedOn'], ['payments', 'paymentMethod']];

    private RecordedAccount $account;

    private SteppingClock $clock;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->account = new RecordedAccount;
    }

    public function test_the_manifest_declares_its_page_and_the_class_describes_one(): void
    {
        $manifest = PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'WildApricot');

        $this->assertContains(PluginOwnAbility::DescribesPage, $manifest->abilities);
        $this->assertContains(PluginPage::class, class_implements(WildApricotImportSource::class));
    }

    public function test_with_no_settings_the_table_lists_every_field_in_order_none_mapped(): void
    {
        $sections = $this->sourceWith([])->sections();

        $this->assertSame(['fieldMap'], array_map(static fn (object $section): string => $section->key, $sections));
        $table = $this->table($sections, 'fieldMap');
        $this->assertSame(['section', 'field', 'required', 'status', 'readsFrom', 'how'], array_map(static fn (object $column): string => $column->key, $table->columns));
        $expected = [];
        foreach (['people' => ImportFields::PEOPLE, 'memberships' => ImportFields::MEMBERSHIPS, 'invoices' => ImportFields::INVOICES, 'invoiceLines' => ImportFields::INVOICE_LINES, 'payments' => ImportFields::PAYMENTS] as $section => $fields) {
            foreach ($fields as $field) {
                $expected[] = [$section, $field];
            }
        }
        $this->assertSame($expected, array_map(static fn (PluginRow $row): array => [$row->cells['section']->text, $row->cells['field']->text], $table->rows));
        $builtIn = [['memberships', 'personRef', 'The contact itself'], ['invoices', 'voidedOn', 'VoidedDate']];
        $noSource = [['memberships', 'startsOn'], ['invoiceLines', 'termStartsOn'], ['invoiceLines', 'termEndsOn']];
        foreach ($table->rows as $row) {
            $at = [$row->cells['section']->text, $row->cells['field']->text];
            $this->assertSame(in_array($at, self::REQUIRED, true), $row->cells['required']->boolean, implode('.', $at).' is required or not.');
            $this->assertNull($row->cells['status']->tone);
            $status = $row->cells['status']->text;
            if (in_array($at, array_map(static fn (array $one): array => [$one[0], $one[1]], $builtIn), true)) {
                $this->assertSame('Built in', $status);
            } elseif (in_array($at, $noSource, true)) {
                $this->assertSame('No source', $status);
                $this->assertNotEmpty($row->cells['how']->text);
            } else {
                $this->assertSame(['Not mapped', false, false], [$status, isset($row->cells['readsFrom']), isset($row->cells['how'])], implode('.', $at).' is not mapped.');
            }
        }
        foreach ($builtIn as [$section, $field, $place]) {
            $row = $this->row($table, $section, $field);
            $this->assertSame([$place, 'As it is'], [$row->cells['readsFrom']->text, $row->cells['how']->text]);
        }
        $this->assertSame('The account gives no day of a line\'s term, and none is read out of its words.', $this->row($table, 'invoiceLines', 'termStartsOn')->cells['how']->text);
    }

    public function test_with_a_map_each_entry_is_mapped_saying_how_it_reads_and_the_rest_not(): void
    {
        $map = str_replace('"groups": "Group participation"', '"groups": "Group participation", "signatures": {"waiver-id": "Sample waiver", "agreement-id": {"from": "Sample agreement", "equals": "Signed"}}', WildApricotImportSourceTest::FIELD_MAP);
        $table = $this->table($this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => $map])->sections(), 'fieldMap');

        $fields = array_map(static fn (PluginRow $row): string => $row->cells['section']->text.'.'.$row->cells['field']->text, $table->rows);
        $this->assertSame(['people.groups', 'people.accessCard', 'people.secondAccessCard', 'people.signatures.waiver-id', 'people.signatures.agreement-id', 'memberships.personRef'], array_slice($fields, 10, 6), 'The signatures are a row an agreement, in their place.');
        $name = $this->row($table, 'people', 'name');
        $this->assertSame(['Mapped', PluginTone::Good, true], [$name->cells['status']->text, $name->cells['status']->tone, $name->cells['required']->boolean]);
        $this->assertSame(['FirstName, LastName', 'As they are'], [$name->cells['readsFrom']->text, $name->cells['how']->text]);
        $this->assertSame('As it is', $this->row($table, 'people', 'email')->cells['how']->text);
        $this->assertSame('Yes where it is "Automatic"; no where it is "Manual"', $this->row($table, 'memberships', 'renewsAutomatically')->cells['how']->text);
        $this->assertSame('Yes where it is "Bundle Administrator"', $this->row($table, 'people', 'householdPayer')->cells['how']->text);
        $this->assertSame('Only where the whole of it has the shape ^U[A-Z0-9]{8,10}$', $this->row($table, 'people', 'chatAccount')->cells['how']->text);
        $this->assertSame('Active: good, PendingRenewal: grace, Lapsed: lapsed, PendingNew: pending, PendingUpgrade: good', $this->row($table, 'memberships', 'status')->cells['how']->text);
        $this->assertSame(['Mapped', 'Group participation'], [$this->row($table, 'people', 'groups')->cells['status']->text, $this->row($table, 'people', 'groups')->cells['readsFrom']->text]);
        $signed = $this->row($table, 'people', 'signatures.agreement-id');
        $this->assertSame(['Mapped', 'Sample agreement', 'Yes where it is "Signed"', false], [$signed->cells['status']->text, $signed->cells['readsFrom']->text, $signed->cells['how']->text, $signed->cells['required']->boolean]);
        $left = $this->row($table, 'people', 'dateOfBirth');
        $this->assertSame(['Not mapped', null], [$left->cells['status']->text, $left->cells['status']->tone]);
        $this->assertSame('Not mapped', $this->row($table, 'invoices', 'dueOn')->cells['status']->text);
        $this->assertSame('Built in', $this->row($table, 'invoices', 'voidedOn')->cells['status']->text);
        $this->assertCount(33, array_filter($table->rows, static fn (PluginRow $row): bool => $row->cells['status']->text === 'Mapped'), 'Every entry of the map is a row Mapped.');
    }

    public function test_the_page_asks_nothing_of_the_account(): void
    {
        $source = $this->sourceWith(['apiKey' => RecordedAccount::KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP]);
        (new AccountApi($this->account->http, $this->clock, new RecordedPause($this->clock)))->account(RecordedAccount::KEY);
        $made = count($this->account->requests());
        $this->assertGreaterThan(0, $made, 'The account records the calls made to it.');

        $source->sections();

        $this->assertCount($made, $this->account->requests());
    }

    public function test_an_action_is_refused_since_the_page_offers_none(): void
    {
        $refused = $this->sourceWith(['apiKey' => RecordedAccount::KEY])->invoke(new PluginActionCall('deleteEverything'));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::ActionRefused, 'This plugin offers no such action.'], [$refused->code, $refused->message]);
        $this->assertSame([], $this->account->requests());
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
