<?php

/*
 * The no-show policy raises no fee, and a block from registering is not a debt (docs/design.md EVT-21,
 * PAY-5). So the type of invoice line `noShowFee` goes, and so does an invoice's mark that it blocks new
 * registrations until paid, which nothing read.
 *
 * Every row that names the type is given the plain fee type, `fee`, once, by its name alone: no amount,
 * day, person or description changes. That is an invoice line, a line of a purchase, a recovery case
 * (which names the type of the line it chases), a discount code limited to the type, and the tax table's
 * row for the type. The tax table holds one row for each type, so where it already has a row for `fee`
 * the row for `noShowFee` is deleted, and the fee's own row stands. Each change goes through the audit
 * path as the system's doing, with a cause that names this migration (AUD-4), one entry for each row.
 *
 * An invoice line is a row of the ledger, which is only ever added to (P7). This is the one other change
 * to written ledger rows that the project lead ruled, as the rename of services to items was (D307): the
 * guard that keeps the ledger added to stands aside for these statements alone, inside the upgrade's
 * transaction, and stands again before anything else runs.
 *
 * Then it drops the column `blocks_registrations` of `invoices`, and forgets the answers kept for a
 * repeat of the two operations whose answer held the mark (OPS-11): raiseInvoice, which also took it, and
 * adjustInvoice. The answers kept of any other operation stay. Run again, it changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AuditAction;
use App\Enums\CredentialType;
use App\Models\Ledger\InvoiceLine;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\LineTypeTaxClass;
use App\Models\Purchases\PurchaseLine;
use App\Models\Recovery\RecoveryCase;
use App\Services\Audit\AuditedConnection;
use App\Support\Audit\Actor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:noNoShowFee';

    /** The type of line that goes. */
    private const string TYPE = 'noShowFee';

    /** The type each row is given in its place. */
    private const string FEE = 'fee';

    /** The operations whose kept answers hold the mark. */
    private const array KEPT_ANSWERS = ['raiseInvoice', 'adjustInvoice'];

    /**
     * Give every row of the type the plain fee type, then drop the mark and forget the kept answers that
     * hold it.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            DB::statement('ALTER TABLE invoice_lines DISABLE TRIGGER ledger_invoice_lines_only_added');
            foreach ((new InvoiceLine)->newQuery()->where('type', self::TYPE)->orderBy('id')->get() as $line) {
                $this->retype($line, 'type');
            }
            DB::statement('ALTER TABLE invoice_lines ENABLE TRIGGER ledger_invoice_lines_only_added');
            foreach ([[new PurchaseLine, 'type'], [new RecoveryCase, 'type'], [new DiscountCode, 'line_type']] as [$model, $column]) {
                foreach ($model->newQuery()->where($column, self::TYPE)->orderBy('id')->get() as $row) {
                    $this->retype($row, $column);
                }
            }
            $feeHasARow = (new LineTypeTaxClass)->newQuery()->where('line_type', self::FEE)->exists();
            foreach ((new LineTypeTaxClass)->newQuery()->where('line_type', self::TYPE)->get() as $row) {
                if ($feeHasARow) {
                    $row->mergeCasts(['line_type' => 'string']);
                    $row->delete();
                } else {
                    $this->retype($row, 'line_type');
                }
            }
        });

        DB::statement('ALTER TABLE invoices DROP COLUMN IF EXISTS blocks_registrations');
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }

    /**
     * Give one row the plain fee type, its type alone, through the audit path: one statement and one
     * entry. A ledger row and a recovery case are never saved by their model, which refuses any change,
     * so the row is written through the path itself.
     *
     * @param  Model  $row  The row, as loaded.
     * @param  string  $column  The column that holds its type.
     *
     * @throws LogicException When the row is not on the guarded connection, or the statement changed no row.
     */
    private function retype(Model $row, string $column): void
    {
        $connection = $row->getConnection();
        if (! $connection instanceof AuditedConnection) {
            throw new LogicException('A record is written only on the guarded connection.');
        }
        // The type is read as the plain word it is stored as: the code no longer knows the old one.
        $row->mergeCasts([$column => 'string']);
        $row->setAttribute($column, self::FEE);
        $table = $row->getTable();
        $key = $row->getKey();
        $connection->recordServices()->auditPath->write($row, AuditAction::Updated, static function () use ($table, $column, $key): bool {
            if (DB::update("UPDATE {$table} SET {$column} = ? WHERE id = ?", [self::FEE, $key]) !== 1) {
                throw new LogicException("The row of {$table} to give the plain fee type was not found.");
            }

            return true;
        });
    }
};
