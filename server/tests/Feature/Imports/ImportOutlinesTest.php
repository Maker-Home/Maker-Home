<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportRequest;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginState;
use App\Models\Imports\ImportedDocument;
use App\Models\Ledger\Payment;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;

/**
 * A source that gives outlines of its invoices and payments (docs/design.md MIG-2, MIG-3, MIG-6, P7): a
 * run reads every outline and only the payers placed here who have a document new here or changed at the
 * source in full, each payer whole and those in force first, for a share of its time; the first bring of a
 * source too large for one run is carried over several, each placing whole payers, bringing no document
 * twice and rewriting no row of the ledger; a run that finds nothing new reads no document in full; a
 * voided invoice is handled from its outline and the documents of a person not placed are listed from
 * theirs; the comparison's figures of the source are the outlines', with what is still to bring counted;
 * a dry run reads the same and writes nothing, and holds no transaction while it reads; a page refused as
 * unavailable is asked again; and a source that gives no outline is never asked for one.
 */
final class ImportOutlinesTest extends ImportsTestCase
{
    /** How many payers the large source holds: more than two groups of a run's full read. */
    private const int PAYERS = 60;

    /** How far the clock moves at each read in full of the large source: more than a run's share at once. */
    private const int SLOW_SECONDS = 20;

    public function test_the_first_bring_of_a_source_larger_than_one_run_is_carried_over_several_runs_whole_payer_by_whole_payer(): void
    {
        $source = $this->outlineSource();
        $this->settings->set(ImportSettings::RUN_SECONDS, ImportSettings::LEAST_RUN_SECONDS);
        $moment = CarbonImmutable::now()->subDays(5);
        $records = [];
        for ($n = 1; $n <= self::PAYERS; $n++) {
            $records[] = self::personRecord("p{$n}", "Payer Sample {$n}");
            $records[] = self::document(self::invoice("inv-{$n}", "p{$n}", $this->day(-20), 1000 + $n), $moment);
            $records[] = self::document(self::payment("pay-{$n}", "p{$n}", 1000 + $n, $this->day(-19), "inv-{$n}"), $moment);
        }
        // The last ten payers' memberships are in force and come first; the first five's are switched off.
        for ($n = self::PAYERS - 9; $n <= self::PAYERS; $n++) {
            $records[] = new ImportedRecord(ImportType::Memberships, "p{$n}", [ImportFields::PERSON_REFERENCE => "p{$n}", ImportFields::PLAN_REFERENCE => 'level', ImportFields::IN_FORCE => true]);
        }
        for ($n = 1; $n <= 5; $n++) {
            $records[] = new ImportedRecord(ImportType::Memberships, "p{$n}", [ImportFields::PERSON_REFERENCE => "p{$n}", ImportFields::PLAN_REFERENCE => 'level', ImportFields::IN_FORCE => false]);
        }
        $this->held->hold($source->name(), ...$records);
        $this->held->slowFullReads($source->name(), self::SLOW_SECONDS);

        $first = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $first->state);
        $this->assertSame([], $this->fullReads($source), 'Nobody was placed before the run, so no payer is read in full.');
        $this->assertSame([], $this->broughtPayers($source));
        $this->assertContains(['invoices', self::PAYERS, 0], $this->comparison($first));
        $this->assertContains([MoneyImport::INVOICES_TO_BRING, self::PAYERS, 0], $this->comparison($first), 'Each payer placed in this run has their documents still to bring.');
        $this->assertContains([MoneyImport::PAYMENTS_TO_BRING, self::PAYERS, 0], $this->comparison($first));
        $this->assertSame([], array_values(array_filter($this->notPlacedOf($first), static fn (UnplacedEntry $line): bool => in_array($line->type, ['invoices', 'payments'], true))), 'What is still to bring is counted, never listed one by one.');

        $brought = [];
        $ledger = $this->ledgerRows($source);
        $runs = 0;
        do {
            $this->held->forgetRequests($source->name());
            $run = $this->importFrom($source);
            $runs++;
            $this->assertSame(ImportRunState::Finished, $run->state);
            $now = $this->broughtPayers($source);
            $this->assertNotSame($brought, $now, 'Every run brings some.');
            $brought = $now;
            $after = $this->ledgerRows($source);
            $this->assertSame($ledger, array_intersect_key($after, $ledger), 'No row of the ledger an earlier run wrote is changed.');
            $ledger = $after;
            foreach ([ImportType::Invoices, ImportType::Payments] as $type) {
                $keys = DB::table($type === ImportType::Invoices ? 'invoices' : 'payments')->where($type === ImportType::Invoices ? 'origin_key' : 'reference', 'like', 'import:'.$source->id->value.':%')
                    ->pluck($type === ImportType::Invoices ? 'origin_key' : 'reference')->all();
                $this->assertSame($keys, array_values(array_unique($keys)), 'No document is brought twice.');
            }
            if ($runs === 1) {
                $expected = [];
                for ($n = self::PAYERS - 9; $n <= self::PAYERS; $n++) {
                    $expected[] = "p{$n}";
                }
                $this->assertSame([], array_values(array_diff($expected, $brought)), 'The payers whose membership is in force are brought first.');
                $this->assertCount(ImportEngine::FULL_READ_PAYERS, $brought, 'One group of payers is read in a run whose share of its time the group used.');
            }
        } while (in_array([MoneyImport::INVOICES_TO_BRING, 0, 0], $this->comparison($run), true) === false && $runs < 10);

        $this->assertSame((int) ceil(self::PAYERS / ImportEngine::FULL_READ_PAYERS), $runs, 'The bring is carried over as many runs as there are groups of payers.');
        $comparison = $this->comparison($run);
        $this->assertContains([MoneyImport::INVOICES_TO_BRING, 0, 0], $comparison, 'The last run shows nothing still to bring.');
        $this->assertContains([MoneyImport::PAYMENTS_TO_BRING, 0, 0], $comparison);
        $this->assertContains(['invoices', self::PAYERS, self::PAYERS], $comparison);
        $this->assertContains(['payments', self::PAYERS, self::PAYERS], $comparison);
        $total = self::PAYERS * 1000 + intdiv(self::PAYERS * (self::PAYERS + 1), 2);
        $this->assertContains(['invoiced total', $total, $total], $comparison);
        $this->assertContains(['paid total', $total, $total], $comparison);
        $this->assertContains(['owed total', 0, 0], $comparison);
        $this->assertCount(self::PAYERS, $brought);
    }

    public function test_a_run_with_nothing_new_reads_no_document_in_full_and_still_compares_every_one(): void
    {
        $source = $this->outlineSource();
        $this->held->hold($source->name(), ...$this->smallSource(CarbonImmutable::now()->subDays(3)));
        $this->importFrom($source);
        $second = $this->importFrom($source);
        $this->assertCount(2, $this->broughtPayers($source), 'The second run brings both payers placed by the first.');
        $this->held->forgetRequests($source->name());

        $third = $this->importFrom($source);

        $this->assertSame([], $this->fullReads($source), 'Nothing is new here or changed at the source, so nothing is read in full.');
        $this->assertNotSame([], array_filter($this->held->requestsOf($source->name()), static fn (array $one): bool => $one[0]->outline), 'Every outline is still read.');
        $this->assertSame([0, 0, 0], [$third->madeCount, $third->unplacedCount, $third->refusedCount]);
        $comparison = $this->comparison($third);
        $this->assertContains(['invoices', 2, 2], $comparison);
        $this->assertContains(['payments', 2, 2], $comparison);
        $this->assertContains(['invoiced total', 3000, 3000], $comparison, 'The source\'s figure is the outline\'s own total.');
        $this->assertContains(['paid total', 3000, 3000], $comparison);
        $this->assertSame($this->comparison($second), $comparison);
    }

    public function test_a_document_changed_at_the_source_has_its_payer_read_whole_again_and_no_other(): void
    {
        $source = $this->outlineSource();
        $moment = CarbonImmutable::now()->subDays(3);
        $this->held->hold($source->name(), ...$this->smallSource($moment));
        $this->importFrom($source);
        $this->importFrom($source);
        $this->held->clear($source->name());
        $records = $this->smallSource($moment);
        $records[4] = self::document(self::payment('pay-b', 'pb', 2000, $this->day(-9), 'inv-b'), $moment->addDay());
        $this->held->hold($source->name(), ...$records);
        $this->held->forgetRequests($source->name());
        $ledger = $this->ledgerRows($source);

        $run = $this->importFrom($source);

        $this->assertSame([['invoices', ['pb']], ['payments', ['pb']]], array_map(static fn (ImportRequest $request): array => [$request->type->value, $request->onlyPeople], $this->fullReads($source)), 'The payer of the changed document is read in full, invoices and payments, and nobody else.');
        $this->assertSame(0, $run->refusedCount, 'It is as it was brought.');
        $this->assertSame($ledger, $this->ledgerRows($source));
        $kept = $this->stored(ImportedDocument::class)->where('plugin_id', $source->recordId)->where('type', 'payments')->where('source_reference', 'pay-b')->sole();
        $this->assertSame($moment->addDay()->format('Y-m-d H:i:s.u'), $kept->source_changed_at?->utc()->format('Y-m-d H:i:s.u'), 'The source\'s new moment is kept.');
        $this->assertTrue($kept->brought);
    }

    public function test_a_voided_invoice_is_handled_from_its_outline_and_a_person_not_placed_is_listed_from_theirs(): void
    {
        $source = $this->outlineSource();
        $moment = CarbonImmutable::now()->subDays(3);
        $this->held->hold($source->name(), ...$this->smallSource($moment));
        $this->importFrom($source);
        $this->importFrom($source);
        $this->held->clear($source->name());
        $records = $this->smallSource($moment);
        $records[1] = new ImportedRecord(ImportType::Invoices, 'inv-a', [ImportFields::PERSON_REFERENCE => 'pa', ImportFields::RAISED_ON => $this->day(-10), ImportFields::TOTAL => 1000, ImportFields::VOIDED_ON => $this->day(-1)], $moment->addDay());
        $records[] = self::document(self::invoice('inv-ghost', 'ghost', $this->day(-4), 700), $moment);
        $records[] = self::document(self::payment('pay-ghost', 'ghost', 700, $this->day(-3), 'inv-ghost'), $moment);
        $records[] = new ImportedRecord(ImportType::Invoices, 'inv-never', [ImportFields::PERSON_REFERENCE => 'pa', ImportFields::RAISED_ON => $this->day(-2), ImportFields::TOTAL => 300, ImportFields::VOIDED_ON => $this->day(-1)], $moment);
        $this->held->hold($source->name(), ...$records);
        $this->held->forgetRequests($source->name());
        $payer = $this->personOf($source, 'pa');

        $run = $this->importFrom($source);

        $this->assertSame([], $this->fullReads($source), 'A voided invoice needs no lines, and a person not placed is not read in full.');
        $gone = array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => $line[0] === 'invoices'));
        $this->assertSame([['invoices', 'inv-a', $payer]], array_map(static fn (array $line): array => [$line[0], $line[1], $line[3]], $gone));
        $this->assertStringContainsString('void it here', $gone[0][2]);
        $this->assertSame([['invoices', 'inv-ghost', 'The person who pays it is not placed.'], ['payments', 'pay-ghost', 'The person who paid is not placed.']], array_map(static fn (UnplacedEntry $line): array => [$line->type, $line->sourceReference, $line->reason], $this->notPlacedOf($run)));
        $comparison = $this->comparison($run);
        $this->assertContains(['invoices here that the source voided', 0, 1], $comparison);
        $this->assertContains(['invoices', 2, 1], $comparison, 'A voided invoice is counted apart, and one of a person not placed is counted at the source.');
        $this->assertContains([MoneyImport::INVOICES_TO_BRING, 0, 0], $comparison, 'Nor is it still to bring: its person is not placed.');
        $this->assertSame(0, DB::table('invoices')->where('origin_key', MoneyImport::invoiceKey($source->id->value, 'inv-never'))->count());
    }

    public function test_a_dry_run_reads_what_the_next_real_run_reads_writes_nothing_and_holds_no_transaction_while_it_reads(): void
    {
        $source = $this->outlineSource();
        $this->held->hold($source->name(), ...$this->smallSource(CarbonImmutable::now()->subDays(3)));
        $this->importFrom($source);
        $level = DB::transactionLevel();
        $this->held->forgetRequests($source->name());
        $counts = fn (): array => [$this->rows('invoices'), $this->rows('payments'), $this->rows('imported_documents'), $this->rows('imported_payment_details')];
        $before = $counts();

        $dry = $this->importFrom($source, true);

        $this->assertSame($before, $counts(), 'It writes nothing.');
        $dryReads = $this->held->requestsOf($source->name());
        $this->assertSame([$level], array_values(array_unique(array_map(static fn (array $one): int => $one[1], $dryReads))), 'No transaction is open while it reads.');
        $this->assertContains([MoneyImport::INVOICES_TO_BRING, 0, 0], $this->comparison($dry));
        $this->assertContains(['invoices', 2, 2], $this->comparison($dry), 'It shows what the next real run would do.');
        $this->held->forgetRequests($source->name());

        $real = $this->importFrom($source);

        $describe = static fn (array $reads): array => array_map(static fn (array $one): array => [$one[0]->type->value, $one[0]->outline, $one[0]->onlyPeople], $reads);
        $this->assertSame($describe($dryReads), $describe($this->held->requestsOf($source->name())), 'The real run reads what the dry run read.');
        $this->assertSame($dry->madeCount, $real->madeCount);
    }

    public function test_a_page_refused_as_unavailable_is_asked_again_four_times_after_a_growing_wait_before_the_run_fails(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('u1', 'Umber Sample'));
        $busy = new Refusal(RefusalCode::Unavailable, 'The account is busy.', 'Busy.');
        $this->held->refuseReads($source->name(), [1, 2, 3, 4], $busy);

        $recovered = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $recovered->state, 'A page given on the last try is read.');
        $this->assertSame([20, 40, 60, 80], $this->pause->waits, 'The waits grow past a minute, so a source\'s limit of requests a minute is waited out.');

        $this->pause->waits = [];
        $this->held->refuseReads($source->name(), [1, 2, 3, 4, 5], $busy);

        $failed = $this->importFrom($source);

        $this->assertSame(ImportRunState::Failed, $failed->state);
        $this->assertSame('The source refused a read: The account is busy.', $failed->failure);
        $this->assertSame([20, 40, 60, 80], $this->pause->waits, 'It is asked again four times, no more.');
        $this->pause->waits = [];
        $this->held->refuseReads($source->name(), [1], new Refusal(RefusalCode::InvalidArgument, 'Not a cursor it gave.', 'Malformed.'));

        $this->assertSame(ImportRunState::Failed, $this->importFrom($source)->state);
        $this->assertSame([], $this->pause->waits, 'Only a page refused as unavailable is asked again.');
    }

    public function test_a_payment_the_source_refunded_is_brought_in_full_and_its_refund_is_counted_against_none_here(): void
    {
        $source = $this->outlineSource();
        $moment = CarbonImmutable::now()->subDays(3);
        $records = $this->smallSource($moment);
        $records[4] = self::document(self::payment('pay-b', 'pb', 2000, $this->day(-9), 'inv-b', [ImportFields::REFUNDED_AMOUNT => 1500]), $moment);
        $this->held->hold($source->name(), ...$records);
        $this->importFrom($source);
        $refunds = [$this->rows('refunds'), $this->rows('refund_lines')];

        $run = $this->importFrom($source);

        $this->assertSame(2000, $this->stored(Payment::class)->where('reference', MoneyImport::paymentKey($source->id->value, 'pay-b'))->sole()->amount, 'It is received in full, as the source\'s payment says.');
        $this->assertSame($refunds, [$this->rows('refunds'), $this->rows('refund_lines')], 'No refund is written.');
        $comparison = $this->comparison($run);
        $this->assertContains([MoneyImport::REFUNDED, 1, 0], $comparison);
        $this->assertContains([MoneyImport::REFUNDED_TOTAL, 1500, 0], $comparison);
        $this->assertContains(['paid total', 3000, 3000], $comparison);
    }

    public function test_a_source_that_gives_no_outline_is_never_asked_for_one_and_the_guard_refuses_one(): void
    {
        $source = $this->outlineSource(false);
        $this->held->hold($source->name(), ...$this->smallSource(CarbonImmutable::now()->subDays(3)));

        $run = $this->importFrom($source);

        $this->assertSame(ImportRunState::Finished, $run->state);
        $this->assertSame([], array_values(array_filter($this->held->requestsOf($source->name()), static fn (array $one): bool => $one[0]->outline)), 'It is read in full, as before.');
        $this->assertNotContains(MoneyImport::INVOICES_TO_BRING, array_map(static fn (array $line): string => $line[0], $this->comparison($run)));
        $guarded = $this->app->make(PluginRegistry::class)->importSource($source);
        $this->assertNotInstanceOf(Refusal::class, $guarded);
        $refused = $guarded->fetch(new ImportRequest(ImportType::Invoices, outline: true));
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::InvalidArgument, $refused->code);
        $outlines = $this->outlineSource();
        $guardedOutlines = $this->app->make(PluginRegistry::class)->importSource($outlines);
        $this->assertNotInstanceOf(Refusal::class, $guardedOutlines);
        $ofPeople = $guardedOutlines->fetch(new ImportRequest(ImportType::People, outline: true));
        $this->assertInstanceOf(Refusal::class, $ofPeople, 'A person has no outline.');
    }

    /**
     * The requests of invoices or payments in full a source was asked since its requests were last
     * forgotten.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return list<ImportRequest>
     */
    private function fullReads(InstalledPlugin $source): array
    {
        return array_values(array_map(static fn (array $one): ImportRequest => $one[0], array_filter($this->held->requestsOf($source->name()), static fn (array $one): bool => ! $one[0]->outline && in_array($one[0]->type, [ImportType::Invoices, ImportType::Payments], true))));
    }

    /**
     * The source's ids of the payers whose invoice and payment are both brought here, in order. A payer
     * with one of the two brought and not the other fails the test, since a payer's documents are brought
     * whole or not at all.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return list<string>
     */
    private function broughtPayers(InstalledPlugin $source): array
    {
        $invoices = DB::table('invoices')->where('origin_key', 'like', MoneyImport::invoiceKey($source->id->value, '').'%')->pluck('origin_key')->map(static fn (mixed $key): string => substr((string) $key, strlen(MoneyImport::invoiceKey($source->id->value, 'inv-'))))->all();
        $payments = DB::table('payments')->where('reference', 'like', MoneyImport::paymentKey($source->id->value, '').'%')->pluck('reference')->map(static fn (mixed $key): string => substr((string) $key, strlen(MoneyImport::paymentKey($source->id->value, 'pay-'))))->all();
        sort($invoices);
        sort($payments);
        $this->assertSame($invoices, $payments, 'Each payer\'s documents are brought whole or not at all.');

        return array_map(static fn (string $id): string => 'p'.$id, $invoices);
    }

    /**
     * Every row of the ledger brought from a source, by table and key, as stored.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return array<string, array<string, mixed>>
     */
    private function ledgerRows(InstalledPlugin $source): array
    {
        $rows = [];
        foreach (DB::table('invoices')->where('origin_key', 'like', 'import:'.$source->id->value.':%')->get() as $invoice) {
            $rows['invoice:'.$invoice->id] = (array) $invoice;
            foreach (DB::table('invoice_lines')->where('invoice_id', $invoice->id)->get() as $line) {
                $rows['line:'.$line->id] = (array) $line;
            }
        }
        foreach (DB::table('payments')->where('reference', 'like', 'import:'.$source->id->value.':%')->get() as $payment) {
            $rows['payment:'.$payment->id] = (array) $payment;
            foreach (DB::table('payment_allocations')->where('payment_id', $payment->id)->get() as $allocation) {
                $rows['allocation:'.$allocation->id] = (array) $allocation;
            }
        }

        return $rows;
    }

    /**
     * Two payers, each with one invoice and the payment of it, as a source that gives outlines holds them.
     *
     * @param  CarbonImmutable  $moment  When the source says each document last changed.
     * @return list<ImportedRecord>
     */
    private function smallSource(CarbonImmutable $moment): array
    {
        return [
            self::personRecord('pa', 'Ash Sample'),
            self::document(self::invoice('inv-a', 'pa', $this->day(-10), 1000), $moment),
            self::document(self::payment('pay-a', 'pa', 1000, $this->day(-9), 'inv-a'), $moment),
            self::personRecord('pb', 'Birch Sample'),
            self::document(self::payment('pay-b', 'pb', 2000, $this->day(-9), 'inv-b'), $moment),
            self::document(self::invoice('inv-b', 'pb', $this->day(-10), 2000), $moment),
        ];
    }

    /**
     * A document as the source says it last changed at a moment.
     *
     * @param  ImportedRecord  $record  The document.
     * @param  CarbonImmutable  $moment  When.
     */
    private static function document(ImportedRecord $record, CarbonImmutable $moment): ImportedRecord
    {
        return new ImportedRecord($record->type, $record->externalId, $record->fields, $moment->toDateTimeImmutable());
    }

    /**
     * An invoice of one fee, as a source holds it in full, with its own total and nothing paid of it.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for its payer.
     * @param  string  $raisedOn  The day it was raised.
     * @param  int  $amount  What its one line comes to, in minor units.
     */
    private static function invoice(string $externalId, string $personRef, string $raisedOn, int $amount): ImportedRecord
    {
        return new ImportedRecord(ImportType::Invoices, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::RAISED_ON => $raisedOn,
            ImportFields::TOTAL => $amount,
            ImportFields::PAID_AMOUNT => $amount,
            ImportFields::lineField(0, ImportFields::LINE_WORDS) => 'Workshop fee',
            ImportFields::lineField(0, ImportFields::LINE_AMOUNT) => $amount,
        ]);
    }

    /**
     * A payment by cash of one invoice, as a source holds it in full.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $personRef  The source's id for who paid.
     * @param  int  $amount  How much, in minor units.
     * @param  string  $receivedOn  The day it was received.
     * @param  string  $pays  The source's id of the invoice it pays.
     * @param  array<string, string|int|float|bool|null>  $more  Other fields.
     */
    private static function payment(string $externalId, string $personRef, int $amount, string $receivedOn, string $pays, array $more = []): ImportedRecord
    {
        return new ImportedRecord(ImportType::Payments, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::AMOUNT => $amount,
            ImportFields::RECEIVED_ON => $receivedOn,
            ImportFields::PAYMENT_METHOD => 'cash',
            ImportFields::paysField(0) => $pays,
            ...$more,
        ]);
    }

    /**
     * An import source of the test's own, in use, that reads people, memberships, invoices and payments,
     * and gives outlines where it is told to.
     *
     * @param  bool  $outlines  Whether it declares that it gives outlines.
     */
    private function outlineSource(bool $outlines = true): InstalledPlugin
    {
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '2',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments', ...($outlines ? ['readsOutlines'] : [])],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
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

    /**
     * The row key of the person here a source's person record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $reference  The source's id for the person.
     */
    private function personOf(InstalledPlugin $source, string $reference): int
    {
        $link = DB::table('import_links')->where('plugin_id', $source->recordId)->where('type', 'person')->where('source_reference', $reference)->first();
        $this->assertNotNull($link);

        return (int) $link->person_id;
    }
}
