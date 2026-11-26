<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceActivity;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Ledger\LedgerReferences;
use Illuminate\Database\Eloquent\Builder;

/**
 * The invoice lines of a person's activity (docs/design.md ADM-2, R525, PAY-5, P6): a line for each
 * invoice that is the person's now, by the one rule of the person's list of invoices
 * ({@see LedgerReader::invoicesOfPayerWithTotals()}), at the moment it was raised. Lines at one moment come
 * by the invoice's id, the greater first, compared byte by byte. A line names the invoice by its
 * reference, its type and what it comes to, read with the page in one statement, and never a reason an
 * admin wrote.
 *
 * The ledger gives a payer's records only to a caller who sees both the payer's name and money
 * ({@see PayerSight}), as the person's list of invoices does: for any other caller it gives no line.
 */
final readonly class InvoiceActivitySource implements ActivitySource
{
    /** How a bound's moment is written into a statement: to the microsecond, with its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  \Closure(): Caller  $caller  Who is calling now, to give the payer's money only to a caller who may see it.
     * @param  LedgerReader  $reader  The ledger.
     * @param  PayerSight  $sight  Whether the caller may be given the payer's money.
     */
    public function __construct(
        private \Closure $caller,
        private LedgerReader $reader,
        private PayerSight $sight,
    ) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Invoice;
    }

    /**
     * The permission that shows its lines: seeing the person's invoices.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function asksReauthentication(): bool
    {
        return false;
    }

    /**
     * The invoices the person pays, counted in one statement; none where the caller may not see them, as no line is given.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        if (! $this->sight->shows(($this->caller)(), $person->publicId())) {
            return 0;
        }

        return CursorPager::cappedCount($this->reader->invoicesOfPayerWithTotals($person));
    }

    /**
     * The person's invoices that the bound lets through, newest first, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function lines(Person $person, ActivityBound $bound, int $limit): array
    {
        if (! $this->sight->shows(($this->caller)(), $person->publicId())) {
            return [];
        }
        $invoices = $this->reader->invoicesOfPayerWithTotals($person);
        self::bounded($invoices, $bound);
        $lines = [];
        foreach ($invoices->orderByDesc('invoices.raised_at')->orderByRaw('invoices.public_id COLLATE "C" DESC')->limit($limit)->get() as $invoice) {
            $lines[] = new ActivityLine(
                InvoiceActivity::Raised,
                $invoice->raised_at->toDateTimeImmutable(),
                $invoice->publicId(),
                [
                    'reference' => LedgerReferences::of($invoice->public_id),
                    'invoiceType' => $invoice->type->value,
                    'total' => (string) (int) $invoice->getAttribute('total'),
                    'currency' => $invoice->currency,
                ],
            );
        }

        return $lines;
    }

    /**
     * Keep the query of invoices to those a bound lets through.
     *
     * @param  Builder<Invoice>  $query  The query; changed in place.
     * @param  ActivityBound  $bound  Where the lines begin.
     */
    private static function bounded(Builder $query, ActivityBound $bound): void
    {
        if ($bound->moment === null) {
            return;
        }
        $moment = $bound->moment->format(self::MOMENT_FORMAT);
        if ($bound->afterRecordId === null) {
            $query->where('invoices.raised_at', $bound->momentIncluded ? '<=' : '<', $moment);

            return;
        }
        $after = $bound->afterRecordId->value;
        $query->where(static fn (Builder $older): Builder => $older->where('invoices.raised_at', '<', $moment)
            ->orWhere(static fn (Builder $same): Builder => $same->where('invoices.raised_at', '=', $moment)->whereRaw('invoices.public_id COLLATE "C" < ?', [$after])));
    }
}
