<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\AuditAction;
use App\Enums\Catalogue\Permission;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Support\Audit\PendingEntry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\ApiTestCase;

/**
 * The database change that removes the no-show fee and an invoice's mark that it blocks new registrations
 * (database/migrations/2026_11_18_471101_remove_the_no_show_fee_and_the_invoices_registration_block.php,
 * docs/design.md EVT-21, PAY-5, D307, AUD-4, OPS-11). The database of before is made by adding the mark
 * back, set on every invoice there is, and by writing a row of each table that names the type: an invoice
 * line, a purchase's line, a recovery case, a discount code and the tax table's row. While the migration
 * is pending, a marked invoice is read and listed without the mark. Afterwards each row is the plain fee type
 * with every other value as it was, with one entry of the system's for each; the tax table's row is
 * deleted where the fee has one, and given the fee type where it has none; the ledger's guard still
 * refuses a change to a written line; the mark is gone, and so are the kept answers of raiseInvoice and
 * adjustInvoice while another operation's stay. Run a second time, it changes nothing more.
 *
 * The old shape is written with plain statements, inside the window the migrator opens, because no code
 * writes it any more, and inside a transaction the test rolls back.
 */
final class RemoveNoShowFeeMigrationTest extends LedgerTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_18_471101_remove_the_no_show_fee_and_the_invoices_registration_block.php';

    /** The cause the migration's entries carry. */
    private const string CAUSE = 'migration:noNoShowFee';

    public function test_every_row_of_the_fee_becomes_the_plain_fee_through_the_trail_and_the_mark_and_the_changed_operations_kept_answers_go(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1500]);
        [, $as] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $this->before($window);
            $read = $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $as)->assertStatus(200)->assertJsonPath('owed.amount', 1500);
            $this->assertArrayNotHasKey('blocksRegistrations', (array) $read->json(), 'While pending, a marked invoice is read without the mark.');
            $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/invoices', headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $invoice->public_id);
            $rows = $window->during(fn (): array => $this->rowsOfTheFee($invoice->id, $payer->id, true));
            $marker = 'k-'.bin2hex(random_bytes(4));
            $now = now();
            foreach (['raiseInvoice', 'adjustInvoice', 'createEvent'] as $operation) {
                $window->during(static fn (): bool => DB::table('idempotency_keys')->insert(['caller' => 'someone', 'operation_id' => $operation, 'key' => $marker, 'request_fingerprint' => 'f', 'status' => 201, 'body' => '{"blocksRegistrations":true}', 'created_at' => $now]));
            }
            $this->assertTrue((bool) DB::table('invoices')->where('id', $invoice->id)->value('blocks_registrations'), 'The invoice of before is marked.');
            $stored = $this->asStored($rows);

            $this->migrate($window);

            foreach (['invoice_lines' => 'type', 'purchase_lines' => 'type', 'recovery_cases' => 'type', 'discount_codes' => 'line_type'] as $table => $column) {
                $after = (array) DB::table($table)->where('public_id', $rows[$table])->sole();
                $this->assertSame([...(array) $stored[$table], $column => 'fee'], $after, "The row of {$table} is the plain fee type, and nothing else of it changed.");
            }
            $this->assertSame(0, DB::table('line_type_tax_classes')->where('public_id', $rows['line_type_tax_classes'])->count(), 'The tax table\'s row of the type goes where the fee has one.');
            $this->assertSame($stored['feeTaxRow'], (array) DB::table('line_type_tax_classes')->where('line_type', 'fee')->sole(), 'The fee\'s own row stands as it was.');
            $this->assertSame([
                $rows['invoice_lines'] => AuditAction::Updated,
                $rows['purchase_lines'] => AuditAction::Updated,
                $rows['recovery_cases'] => AuditAction::Updated,
                $rows['discount_codes'] => AuditAction::Updated,
                $rows['line_type_tax_classes'] => AuditAction::Deleted,
            ], $this->entries(), 'One entry of the system\'s for each row, naming the migration.');
            foreach ($this->heldEntries() as $entry) {
                if ($entry->action === AuditAction::Updated) {
                    $moved = array_values(array_filter($entry->changes, static fn (object $change): bool => $change->before !== $change->after));
                    $this->assertSame([['noShowFee', 'fee']], array_map(static fn (object $change): array => [$change->before, $change->after], $moved), 'Each entry changes the type alone.');
                }
            }

            $this->assertSame(0, DB::table('invoice_lines')->where('type', 'noShowFee')->count());
            $this->assertTheGuardStands($window, (int) DB::table('invoice_lines')->where('public_id', $rows['invoice_lines'])->value('id'));
            $this->assertFalse(Schema::hasColumn('invoices', 'blocks_registrations'), 'The mark is gone.');
            $this->assertSame(['createEvent'], DB::table('idempotency_keys')->where('key', $marker)->pluck('operation_id')->all(), 'Only the answers of the changed operations are forgotten.');
            $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $as)->assertStatus(200)->assertJsonPath('lines.1.type', 'fee');

            $entries = count($this->entries());
            $again = $this->asStored($rows);
            $this->migrate($window);
            $this->assertSame($entries, count($this->entries()), 'A second run writes no entry.');
            $this->assertSame($again, $this->asStored($rows), 'A second run changes nothing.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_tax_table_s_row_of_the_type_becomes_the_fee_s_where_the_fee_has_none(): void
    {
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1000]);
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $this->before($window);
            $rows = $window->during(fn (): array => $this->rowsOfTheFee($invoice->id, $payer->id, false));
            $stored = $this->asStored($rows);

            $this->migrate($window);

            $this->assertSame([...(array) $stored['line_type_tax_classes'], 'line_type' => 'fee'], ApiTestCase::withoutTags((array) DB::table('line_type_tax_classes')->where('public_id', $rows['line_type_tax_classes'])->sole()), 'The row is the fee\'s now, in the same class.');
            $this->assertSame(AuditAction::Updated, $this->entries()[$rows['line_type_tax_classes']] ?? null);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Make the database of before: the mark is added back, set on every invoice there is.
     *
     * @param  MigrationWindow  $window  The window.
     */
    private function before(MigrationWindow $window): void
    {
        $window->during(static function (): void {
            DB::statement('ALTER TABLE invoices ADD COLUMN blocks_registrations boolean NOT NULL DEFAULT true');
            DB::statement('ALTER TABLE invoices ALTER COLUMN blocks_registrations DROP DEFAULT');
        });
    }

    /**
     * Write a row of each table that names the type, with plain statements: a line of the invoice, a
     * purchase's line, a recovery case, a discount code and the tax table's row, with a tax table's row for
     * the fee too where asked.
     *
     * @param  int  $invoiceId  The invoice the line is added to.
     * @param  int  $payerId  The person the case is about.
     * @param  bool  $feeTaxRow  Whether the fee has a row in the tax table.
     * @return array<string, string> Each row's public id, by its table.
     */
    private function rowsOfTheFee(int $invoiceId, int $payerId, bool $feeTaxRow): array
    {
        $now = now();
        $today = $now->format('Y-m-d');
        $ids = [];
        $line = (array) DB::table('invoice_lines')->where('invoice_id', $invoiceId)->sole();
        unset($line['id']);
        $ids['invoice_lines'] = $this->unknownId()->value;
        DB::table('invoice_lines')->insert([...$line, 'public_id' => $ids['invoice_lines'], 'position' => 1, 'type' => 'noShowFee', 'words' => 'Missed a class']);

        $purchase = DB::table('purchases')->insertGetId(['public_id' => $this->unknownId()->value, 'type' => 'item', 'secret_fingerprint' => 'f', 'subject_type' => 'item', 'subject_reference' => 'r', 'subject_name' => 'A thing', 'quantity' => 1, 'address_digest' => 'd', 'saves_method' => false, 'currency' => self::CURRENCY, 'total_amount' => 1200, 'credit_applied' => 0, 'expires_at' => $now->addHour(), 'created_at' => $now, 'updated_at' => $now]);
        $ids['purchase_lines'] = $this->unknownId()->value;
        DB::table('purchase_lines')->insert(['public_id' => $ids['purchase_lines'], 'purchase_id' => $purchase, 'position' => 0, 'type' => 'noShowFee', 'for_reference' => 'r', 'words' => 'Missed a class', 'list_amount' => 1200, 'adjustments' => '[]', 'taxes' => '[]', 'created_at' => $now, 'updated_at' => $now]);

        $ids['recovery_cases'] = $this->unknownId()->value;
        DB::table('recovery_cases')->insert(['public_id' => $ids['recovery_cases'], 'payer_person_id' => $payerId, 'type' => 'noShowFee', 'for_record' => 'r', 'cause' => 'invoiceNotPaid', 'opened_at' => $now, 'opened_on' => $today, 'created_at' => $now, 'updated_at' => $now]);

        $ids['discount_codes'] = $this->unknownId()->value;
        DB::table('discount_codes')->insert(['public_id' => $ids['discount_codes'], 'code' => 'CODE'.strtoupper(bin2hex(random_bytes(4))), 'words' => 'Off a fee', 'line_type' => 'noShowFee', 'amount_off' => 500, 'amount_off_currency' => self::CURRENCY, 'starts_on' => $today, 'created_at' => $now, 'updated_at' => $now]);

        DB::table('line_type_tax_classes')->whereIn('line_type', ['fee', 'noShowFee'])->delete();
        $ids['line_type_tax_classes'] = $this->unknownId()->value;
        DB::table('line_type_tax_classes')->insert(['public_id' => $ids['line_type_tax_classes'], 'line_type' => 'noShowFee', 'tax_class_id' => null, 'advised_by' => 'The accountant', 'created_at' => $now, 'updated_at' => $now]);
        if ($feeTaxRow) {
            DB::table('line_type_tax_classes')->insert(['public_id' => $this->unknownId()->value, 'line_type' => 'fee', 'tax_class_id' => null, 'advised_by' => null, 'created_at' => $now, 'updated_at' => $now]);
        }

        return $ids;
    }

    /**
     * Each row as stored, by its table, with the fee's row of the tax table under `feeTaxRow`.
     *
     * @param  array<string, string>  $rows  Each row's public id, by its table.
     * @return array<string, ?array<string, mixed>>
     */
    private function asStored(array $rows): array
    {
        $stored = [];
        foreach ($rows as $table => $publicId) {
            $row = DB::table($table)->where('public_id', $publicId)->first();
            $stored[$table] = $row === null ? null : (array) $row;
        }
        $fee = DB::table('line_type_tax_classes')->where('line_type', 'fee')->first();
        $stored['feeTaxRow'] = $fee === null ? null : (array) $fee;

        return $stored;
    }

    /**
     * The migration's entries the open transaction holds.
     *
     * @return list<PendingEntry>
     */
    private function heldEntries(): array
    {
        $connection = DB::connection();
        $this->assertInstanceOf(AuditedConnection::class, $connection);

        return array_values(array_filter($connection->heldAuditEntries(), static fn (object $entry): bool => $entry->actor->cause === self::CAUSE));
    }

    /**
     * What each of the migration's entries did, by the record it names.
     *
     * @return array<string, AuditAction>
     */
    private function entries(): array
    {
        $entries = [];
        foreach ($this->heldEntries() as $entry) {
            $entries[$entry->recordPublicId] = $entry->action;
        }

        return $entries;
    }

    /**
     * The ledger's guard still refuses a change to a written line's type.
     *
     * @param  MigrationWindow  $window  The window.
     * @param  int  $lineId  The line.
     */
    private function assertTheGuardStands(MigrationWindow $window, int $lineId): void
    {
        try {
            $window->during(static fn (): int => DB::transaction(static fn (): int => DB::update("UPDATE invoice_lines SET type = 'classSeat' WHERE id = ?", [$lineId])));
            $this->fail('A written line\'s type was changed.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('only ever added to', $refused->getMessage());
        }
    }

    /**
     * Run the migration inside the window the migrator opens.
     *
     * @param  MigrationWindow  $window  The window.
     */
    private function migrate(MigrationWindow $window): void
    {
        $window->during(static function (): void {
            (require database_path('migrations/'.self::MIGRATION))->up();
        });
    }
}
