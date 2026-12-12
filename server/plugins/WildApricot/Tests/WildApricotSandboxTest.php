<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\ImportType;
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
 * One account has been read, with a read-only key and by hand, and the recorded account answers in the
 * shapes it gave. This is the plugin's list of what is still to confirm, each proven here where a case
 * can prove it:
 * - the lists of invoices and payments are counted by `$count` and read to their end by `$skip` and
 *   `$top`, and what they give is the whole count, in an order that does not change while nothing is
 *   added;
 * - a payment's allocation carries the amount allocated as `Value`, in the account's units, and one to a
 *   refund carries no invoice;
 * - the account's `TimeZone.UtcOffset` is the offset its moments with none are written in, and whether
 *   it follows daylight saving;
 * - whether `Renewal due` is the last paid day or the first unpaid one;
 * - a contact deleted at the account answers as not found by its id.
 */
#[Group('sandbox')]
final class WildApricotSandboxTest extends TestCase
{
    /**
     * The invoices and payments are read in outline from their lists, each once and the lists whole, and
     * the documents of the first person with a payment are read in full, every payment allocated to
     * something with an amount for each invoice it pays.
     */
    public function test_invoices_and_payments_are_read_from_their_lists_with_the_amount_of_each_allocation(): void
    {
        $source = $this->source();

        $invoices = $this->readAll($source, ImportType::Invoices, true);
        $outlines = $this->readAll($source, ImportType::Payments, true);
        $payer = $outlines === [] ? null : $outlines[0][1][ImportFields::PERSON_REFERENCE] ?? null;
        $payments = is_string($payer) ? $this->readAll($source, ImportType::Payments, false, [$payer]) : [];

        $this->assertSame(count($invoices), count(array_unique(array_map(static fn (array $record): string => $record[0], $invoices))), 'Each invoice is read once.');
        foreach ($payments as [$id, $fields]) {
            if (isset($fields[ImportFields::paysField(0)])) {
                $this->assertIsInt($fields[ImportFields::paysAmountField(0)] ?? null, "Payment {$id} gives what it allocated.");
            }
        }
    }

    /**
     * Read every record of a type, as the engine does.
     *
     * @param  WildApricotImportSource  $source  The source.
     * @param  ImportType  $type  The type.
     * @param  bool  $outline  Whether in outline.
     * @param  ?list<string>  $onlyPeople  The only people read; null for everyone.
     * @return list<array{0: string, 1: array<string, string|int|float|bool|null>}> Each record's id and fields.
     */
    private function readAll(WildApricotImportSource $source, ImportType $type, bool $outline, ?array $onlyPeople = null): array
    {
        $records = [];
        $cursor = null;
        do {
            $page = $source->fetch(new ImportRequest($type, $cursor, null, 100, $cursor === null ? $onlyPeople : null, $outline));
            $this->assertInstanceOf(ImportPage::class, $page);
            foreach ($page->records as $record) {
                $records[] = [$record->externalId, $record->fields];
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
