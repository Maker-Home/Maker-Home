<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Relationships;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/invoices/{invoiceId}`: one invoice (docs/design.md PAY-5, PAY-13, PAY-19, ADM-1, W-15, readInvoice),
 * laid out as a traditional invoice (<x-feature::billing.invoice-document>), which prints as one: who issued it, who it is billed
 * to, the balance due, each line with how its price was reached and what voids and amounts waived took off it,
 * the totals with each tax, the payments that paid it, each leading to its page; and beside it who pays it,
 * who it was raised for where it passed to a new payer, where it came from and why, and its corrections. A
 * holder of each permission is offered: Record a payment
 * made outside ({@see ShowRecordPayment}), Adjust on each line ({@see ShowAdjustInvoice}), and Charge the
 * saved card, an "are you sure" box that names the amount and the person ({@see ChargeInvoice}).
 *
 * The invoice has no field of its own, so its page stands under the record head with no Save: Record a
 * payment, its one main act, stands where Save would, and Charge the saved card in More. Opened from the
 * list of invoices, with the list's address in `from`, it steps to the invoice before and after in that list,
 * with its place and the total (readInvoiceNeighbors, R526, {@see Stepping}). Opened from another page of the
 * site, as a person's page, a payment or a recovery case, Back alone leads there, its address kept
 * ({@see OpenedFrom}), to the Billing tab where that is the person's page; opened any other way, Back alone leads to the list with nothing set. It makes one
 * call, and two when opened from the list.
 */
final readonly class ShowInvoice
{
    /** The charge's form on the page, as its refusal names it. */
    public const string CHARGE_FORM = 'charge';

    /** The parts a modal opened from the head redraws once it is saved (public/assets/parts.js): every part, the head first. */
    public const string HEAD = 'invoiceHead invoiceActs invoiceFacts invoiceGlance invoiceGlanceSummary invoiceGlanceCorrections';

    /** The parts the charge of the saved card redraws: every part, the notices under the head first, where its refusal stands when its box is no longer drawn. */
    public const string CHARGE = 'invoiceActs invoiceHead invoiceFacts invoiceGlance invoiceGlanceSummary invoiceGlanceCorrections';

    /** The parts a line's Adjust redraws once it is saved: every part, the lines' first. */
    public const string DETAILS = 'invoiceFacts invoiceHead invoiceActs invoiceGlance invoiceGlanceSummary invoiceGlanceCorrections';

    /** What Back says where the page leads back to the list. */
    public const string BACK_TO = 'Invoices';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  IdempotencyKeys  $keys  The key the charge carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Who is signed in, whose own invoice they may pay themselves.
     */
    public function __construct(
        private ApiPool $pool,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $invoiceId  The invoice's id, from the path.
     */
    public function __invoke(Request $request, string $invoiceId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $invoice = $this->pool->readInvoice($invoiceId)->answer();
        if ($invoice instanceof Refusal) {
            return $this->pages->refusedPage($invoice, 'readInvoice', 'Invoice');
        }
        $steps = $this->stepping->steps($request, InvoiceList::ROUTE, InvoiceList::OPERATION, $invoiceId, 'admin.invoices.show', 'invoiceId') ?? PayerBillingReader::toBilling(OpenedFrom::backAlone($request, $this->urls->route(InvoiceList::ROUTE), self::BACK_TO));

        $owes = $invoice->owed->amount > 0 && ! $invoice->broughtByImport;
        $relationships = Relationships::named($this->access->id(), [Relationship::Own->value => [$invoice->payer->id]]);

        return new Response($this->views->make('admin.money.invoices.show', [
            'invoice' => $invoice,
            'steps' => $steps,
            'kept' => OpenedFrom::kept($request),
            'owes' => $owes,
            'chargeKey' => $this->keys->forForm($request, self::CHARGE_FORM),
            'relationships' => $relationships,
            // The charge's box is not drawn for an invoice no longer owed, nor for a person who may not charge it (its line is then disabled), so its refusal stands as a notice.
            'chargeRefusedAsNotice' => ! ($owes && $this->access->mayCallAs('payInvoiceWithSavedMethod', $relationships)),
        ])->render());
    }
}
