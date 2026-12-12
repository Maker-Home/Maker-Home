<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Activity\ActivitySource;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceActivity;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Support\Activity\ActivityLine;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;
use App\Support\Ledger\LedgerReferences;

/**
 * The invoice lines of a person's activity (docs/design.md ADM-2, R525, PAY-5, P6): a line for each
 * invoice that is the person's now, by the one rule of the person's list of invoices
 * ({@see LedgerReader::invoicesOfPayerWithTotals()}), at the moment it was raised. Lines at one moment come
 * by the invoice's id, the greater first, compared byte by byte. A line names the invoice by its
 * reference, its type and what it comes to, read with the page in one statement, and never a reason an
 * admin wrote.
 *
 * The ledger gives a payer's records only to a caller who sees both the payer's name and money
 * ({@see PayerVisibility}), as the person's list of invoices does: for any other caller it gives no line.
 */
final readonly class InvoiceActivitySource implements ActivitySource
{
    /**
     * @param  \Closure(): Caller  $caller  Who is calling now, to give the payer's money only to a caller who may see it.
     * @param  LedgerReader  $reader  The ledger.
     * @param  PayerVisibility  $visibility  Whether the caller may be given the payer's money.
     */
    public function __construct(
        private \Closure $caller,
        private LedgerReader $reader,
        private PayerVisibility $visibility,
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
    public function isReauthenticationRequired(): bool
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
        if (! $this->visibility->shows(($this->caller)(), $person->publicId())) {
            return 0;
        }

        return CursorPager::cappedCount($this->reader->invoicesOfPayerWithTotals($person));
    }

    /**
     * The person's invoices that the bound lets through, in its direction, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function listLines(Person $person, MergedBound $bound, int $limit): array
    {
        if (! $this->visibility->shows(($this->caller)(), $person->publicId())) {
            return [];
        }
        $invoices = $this->reader->invoicesOfPayerWithTotals($person);
        $bound->keep($invoices, 'invoices.raised_at', 'invoices.public_id');
        $lines = [];
        foreach ($bound->ordered($invoices, 'invoices.raised_at', 'invoices.public_id')->limit($limit)->get() as $invoice) {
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
}
