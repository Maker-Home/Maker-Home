<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\ImportKind;
use App\Enums\Integrations\PluginState;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Ledger\Payment;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\Tests\RecordedAccount;
use Plugins\WildApricot\Tests\RecordedPause;
use Plugins\WildApricot\Tests\SteppingClock;
use Plugins\WildApricot\Tests\WildApricotImportSourceTest;
use Plugins\WildApricot\WildApricotImportSource;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;

/**
 * Nothing of a card but its last four digits is kept from an import (docs/design.md P4, MIG-13): the
 * text the account writes on a payment by card is read by the plugin for its four digits alone, and a
 * value of any other shape gives none, while the payment itself is brought. The text is then in no
 * record, no note, no line of the comparison or of what was not placed, no audit entry and no log line:
 * every table of the run's database and every line logged are searched for it, and each search is
 * shown to find what is there.
 */
final class ImportCardTextTest extends ImportsTestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_a_method_of_another_shape_is_written_nowhere_and_its_payment_still_comes(): void
    {
        $tail = random_int(1000, 9999);
        $other = "Card on file 7311 9902 {$tail}";
        $source = $this->moneySource();
        $clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $account = new RecordedAccount;
        $contact = random_int(100_000, 900_000);
        $account->hold(RecordedAccount::contact($contact, 'Card', $clock->now()));
        $date = (new \DateTimeImmutable($this->day(-4)))->format('Y-m-d\T00:00:00');
        $account->holdPayment($contact + 1, $contact, $date, 30.0, 'Credit card', "Visa card ending with *{$tail}", []);
        $account->holdPayment($contact + 2, $contact, $date, 20.0, 'Credit card', $other, []);
        $plugin = new WildApricotImportSource(new PluginContext('WildApricot', new PluginSettings(['apiKey' => RecordedAccount::KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP]), new MemoryPluginStore), new AccountApi($account->http, $clock, new RecordedPause($clock)));
        foreach ([ImportKind::People, ImportKind::Invoices, ImportKind::Payments] as $kind) {
            $cursor = null;
            do {
                $page = $plugin->read(new ImportRequest($kind, $cursor));
                $this->assertInstanceOf(ImportPage::class, $page);
                $this->held->hold($source->name(), ...$page->records);
                $cursor = $page->nextCursor;
            } while ($cursor !== null);
        }

        $this->importFrom($source);

        $byCard = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, (string) ($contact + 1)))->sole();
        $this->assertSame((string) $tail, $this->stored(ImportedPaymentDetail::class)->where('payment_id', $byCard->id)->sole()->card_last_digits);
        $otherShape = $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, (string) ($contact + 2)))->sole();
        $this->assertSame(2000, $otherShape->amount, 'The payment of another shape still comes.');
        $this->assertSame(0, $this->stored(ImportedPaymentDetail::class)->where('payment_id', $otherShape->id)->whereNotNull('card_last_digits')->count(), 'And gives no digits.');
        foreach ([$other, '7311 9902', 'card ending with'] as $text) {
            $this->assertFalse($this->storedAnywhere($text), 'A method\'s text is in a table.');
            $this->assertFalse($this->logged($text), 'A method\'s text is in the log.');
        }

        $this->log->info('Planted', ['text' => $other]);
        $this->assertTrue($this->logged($other), 'The search of the log finds the text where it is put on purpose.');
        $this->assertTrue($this->storedAnywhere("contact-{$contact}@example.org"), 'And the search of the tables finds what was brought.');
    }

    /**
     * Whether a text is in any row of any table of the run's database.
     *
     * @param  string  $text  The text.
     */
    private function storedAnywhere(string $text): bool
    {
        foreach (DB::select('select tablename from pg_tables where schemaname = current_schema() order by tablename') as $table) {
            $name = (string) $table->tablename;
            $found = DB::selectOne('select count(*) as found from "'.str_replace('"', '""', $name).'" t where position(? in row_to_json(t)::text) > 0', [$text]);
            if ((int) $found->found > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a text is in any line logged, its message or its context.
     *
     * @param  string  $text  The text.
     */
    private function logged(string $text): bool
    {
        return str_contains(json_encode($this->log->entries(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $text);
    }

    /**
     * An import source of the test's own, in use, that reads people, memberships, invoices and payments.
     */
    private function moneySource(): InstalledPlugin
    {
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed);
        $administration = $this->app->make(PluginAdministration::class);
        $enabled = $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($installed, PluginState::InUse)));
        $this->assertInstanceOf(InstalledPlugin::class, $enabled);

        return $enabled;
    }
}
