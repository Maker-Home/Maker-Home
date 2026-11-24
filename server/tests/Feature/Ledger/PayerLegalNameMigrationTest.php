<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerLegalNameColumns;
use Database\Fixtures\LedgerFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The database change that keeps the payer's legal name on an invoice and a payment
 * (database/migrations/2026_11_19_502101_keep_the_payers_legal_name_on_invoices_and_payments.php,
 * docs/design.md MEM-13, PAY-5, P7, OPS-11). The database of before is made by dropping the two columns.
 * While the migration is pending, an invoice and a payment are still written. The migration changes no
 * row written before and writes no entry for one; such a row keeps no name and is read with the legal name
 * of the person it was written for as it is now. The ledger's guard still refuses a change to the column,
 * and a second run changes nothing.
 *
 * The old shape is made with plain statements, inside the window the migrator opens, and inside a
 * transaction the test rolls back.
 */
final class PayerLegalNameMigrationTest extends LedgerTestCase
{
    /** The migration under test, by its file name. */
    private const string MIGRATION = '2026_11_19_502101_keep_the_payers_legal_name_on_invoices_and_payments.php';

    public function test_rows_written_before_keep_no_name_and_read_the_present_one(): void
    {
        $records = $this->app->make(PersonRecords::class);
        $payer = $records->setLegalName($this->people->person(), 'Before Name');
        $this->assertInstanceOf(Person::class, $payer);
        [, $as] = $this->signedIn([Permission::MoneyInvoiceView, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $window = $this->app->make(MigrationWindow::class);
        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('ALTER TABLE invoices DROP COLUMN payer_legal_name');
                DB::statement('ALTER TABLE payments DROP COLUMN payer_legal_name');
            });
            $this->app->instance(PayerLegalNameColumns::class, new PayerLegalNameColumns($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(LedgerReader::class);
            $this->app->forgetInstance(Ledger::class);
            $this->ledgerRows = $this->app->make(LedgerFixture::class);
            $invoice = $this->ledgerRows->invoice($payer, [800]);
            $payment = $this->ledgerRows->pay($invoice);
            $before = $this->rows($invoice->id, $payment->id);
            $entries = $this->heldEntries();

            $this->migrate($window);

            $this->assertSame([
                'invoices' => [...$before['invoices'], 'payer_legal_name' => null],
                'payments' => [...$before['payments'], 'payer_legal_name' => null],
            ], ApiTestCase::withoutTags($this->rows($invoice->id, $payment->id)), 'No row written before is changed.');
            $this->assertSame($entries, $this->heldEntries(), 'The migration writes no entry.');
            $this->assertInstanceOf(Person::class, $records->correctLegalName($payer->refresh(), 'Present Name', null, null));
            $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $as)->assertStatus(200)->assertJsonPath('raisedFor.legalName', 'Present Name');
            $this->callOperation('GET', '/api/v1/payments/'.$payment->public_id, headers: $as)->assertStatus(200)->assertJsonPath('payerLegalName', 'Present Name');

            $this->assertTheGuardStands($window, $payment->id);

            $again = $this->rows($invoice->id, $payment->id);
            $entries = $this->heldEntries();
            $this->migrate($window);
            $this->assertSame($again, $this->rows($invoice->id, $payment->id), 'A second run changes nothing.');
            $this->assertSame($entries, $this->heldEntries(), 'A second run writes no entry.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * An invoice's row and a payment's, as stored.
     *
     * @param  int  $invoiceKey  The invoice.
     * @param  int  $paymentKey  The payment.
     * @return array{invoices: array<string, mixed>, payments: array<string, mixed>}
     */
    private function rows(int $invoiceKey, int $paymentKey): array
    {
        return ['invoices' => (array) DB::table('invoices')->where('id', $invoiceKey)->sole(), 'payments' => (array) DB::table('payments')->where('id', $paymentKey)->sole()];
    }

    /**
     * How many entries the trail holds of this test so far.
     */
    private function heldEntries(): int
    {
        $connection = DB::connection();
        $this->assertInstanceOf(AuditedConnection::class, $connection);

        return count($connection->heldAuditEntries());
    }

    /**
     * The ledger's guard still refuses a change to the name a payment keeps.
     *
     * @param  MigrationWindow  $window  The window.
     * @param  int  $paymentKey  The payment.
     */
    private function assertTheGuardStands(MigrationWindow $window, int $paymentKey): void
    {
        try {
            $window->during(static fn (): int => DB::transaction(static fn (): int => DB::update("UPDATE payments SET payer_legal_name = 'Rewritten' WHERE id = ?", [$paymentKey])));
            $this->fail('A written payment\'s legal name was changed.');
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
