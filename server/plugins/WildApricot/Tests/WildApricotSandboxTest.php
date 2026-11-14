<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\ImportKind;
use App\Support\Imports\ImportFields;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\Group;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\Pause;
use Plugins\WildApricot\WildApricotImportSource;
use Psr\Clock\ClockInterface;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\TestCase;

/**
 * The plugin's reading of money against a real account, in the sandbox group, which the default run
 * leaves out: run on purpose with `mh test sandbox`, with `MH_SANDBOX_WILD_APRICOT` set to a JSON object
 * holding the plugin's settings (`settings`) for a key with the read-only access setting and a field map
 * that reads invoices and payments. It only reads, and changes nothing on the account. Skipped when it
 * is not set.
 *
 * No account has been tried yet. What only the account can show is built to the vendor's published
 * documentation, the recorded account answers as that documentation does, and this is the plugin's list
 * of what is still to confirm, each proven here where a case can prove it:
 * - the lists of invoices and payments page by `$skip` and `$top`, a hundred to a call, under `Invoices`
 *   and `Payments`, in an order that does not change while nothing is added;
 * - `includeVoided` lists a voided invoice, with `idsOnly` as well, and a voided invoice carries its
 *   `VoidedDate`;
 * - a payment's allocation carries the amount allocated as `Value`, in the account's units;
 * - a payment allocated to nothing answers `AllocatedValue` 0, and a donation's payment is `Type`
 *   `DonationPayment`;
 * - a payment's `UpdatedDate` moves when it is allocated to an invoice after it was made, so a read of
 *   what changed since finds it; and the time zone `UpdatedDate` and `CreatedDate` are written in;
 * - a whole read of a real account's invoices and payments, with their allocations, fits inside an
 *   import run's time limit.
 */
#[Group('sandbox')]
final class WildApricotSandboxTest extends TestCase
{
    /**
     * The invoices are read from their list, each once, and every payment allocated to something is read
     * with an amount for each invoice it pays.
     */
    public function test_invoices_and_payments_are_read_from_their_lists_with_the_amount_of_each_allocation(): void
    {
        $source = $this->source();

        $invoices = $this->readAll($source, ImportKind::Invoices);
        $payments = $this->readAll($source, ImportKind::Payments);

        $this->assertSame(count($invoices), count(array_unique(array_map(static fn (array $record): string => $record[0], $invoices))), 'Each invoice is read once.');
        foreach ($payments as [$id, $fields]) {
            if (isset($fields[ImportFields::paysField(0)])) {
                $this->assertIsInt($fields[ImportFields::paysAmountField(0)] ?? null, "Payment {$id} gives what it allocated.");
            }
        }
    }

    /**
     * Read every record of a kind, as the engine does.
     *
     * @param  WildApricotImportSource  $source  The source.
     * @param  ImportKind  $kind  The kind.
     * @return list<array{0: string, 1: array<string, string|int|float|bool|null>}> Each record's id and fields.
     */
    private function readAll(WildApricotImportSource $source, ImportKind $kind): array
    {
        $records = [];
        $cursor = null;
        do {
            $page = $source->read(new ImportRequest($kind, $cursor));
            $this->assertInstanceOf(ImportPage::class, $page);
            foreach ($page->records as $record) {
                $records[] = [$record->outsideId, $record->fields];
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $records;
    }

    /**
     * The source over the real account; the test is skipped when no settings are given.
     */
    private function source(): WildApricotImportSource
    {
        $given = $this->app->make(Repository::class)->get('sandbox.WildApricot');
        $sandbox = is_string($given) ? json_decode($given, true) : null;
        if (! is_array($sandbox) || ! is_array($sandbox['settings'] ?? null)) {
            $this->markTestSkipped('MH_SANDBOX_WILD_APRICOT is not set to an account\'s settings.');
        }
        $settings = [];
        foreach ($sandbox['settings'] as $key => $value) {
            if (is_string($key) && (is_string($value) || is_int($value))) {
                $settings[$key] = $value;
            }
        }

        return new WildApricotImportSource(
            new PluginContext('WildApricot', new PluginSettings($settings), new MemoryPluginStore),
            new AccountApi($this->app->make(Factory::class), $this->app->make(ClockInterface::class), new Pause),
        );
    }
}
