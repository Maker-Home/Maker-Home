<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/invoices/{invoiceId}`: one invoice (docs/design.md PAY-5, PAY-19, ADM-1, W-15, readInvoice):
 * who pays it, and, under its head, who it was raised for where it passed to a new payer, where it came from and why, each line with its taxes, what voids and amounts waived took
 * off it, what was paid of it and given back, and what is still owed; the payments that paid it, each
 * leading to its page; and what it comes to. A holder of each permission is offered: Record a payment
 * made outside ({@see ShowRecordPayment}), Adjust on each line ({@see ShowAdjustInvoice}), and Charge the
 * saved card, an "are you sure" box that names the amount and the person ({@see ChargeInvoice}). Above
 * its head stands the way back to the list: opened from the list, with the list's address in `from`, it
 * steps to the invoice before and after in that list, with its place and the total (readInvoiceNeighbors,
 * R526, {@see Stepping}); opened any other way, Back alone, to the list with nothing set. It makes one
 * call, and two when opened from the list.
 */
final readonly class ShowInvoice
{
    /** The charge's form on the page, as its refusal names it. */
    public const string CHARGE_FORM = 'charge';

    /** The parts a modal opened from the head redraws once it is saved (public/assets/parts.js): every part, the head first. */
    public const string HEAD = 'invoiceHead invoiceCharge invoiceFacts';

    /** The parts the charge of the saved card redraws where it is refused: every part, the charge's first. */
    public const string CHARGE = 'invoiceCharge invoiceHead invoiceFacts';

    /** The parts a line's Adjust redraws once it is saved: every part, the lines' first. */
    public const string FACTS = 'invoiceFacts invoiceHead invoiceCharge';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  IdempotencyKeys  $keys  The key the charge carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address in `from`.
     * @param  string  $invoiceId  The invoice's id, from the path.
     */
    public function __invoke(Request $request, string $invoiceId): Response
    {
        $invoice = $this->api->readInvoice($invoiceId);
        if ($invoice instanceof Refusal) {
            return $this->pages->refusedPage($invoice, 'readInvoice', 'Invoice');
        }
        $steps = $this->stepping->steps($request, InvoiceList::ROUTE, $invoiceId, 'admin.invoices.show', 'invoiceId') ?? Steps::backAlone($this->urls->route(InvoiceList::ROUTE));

        return new Response($this->views->make('admin.money.invoices.show', [
            'invoice' => $invoice,
            'steps' => $steps,
            'owes' => $invoice->owed->amount > 0 && ! $invoice->broughtByImport,
            'mayRecordPayment' => $this->access->holds(PermissionKey::MoneyInvoiceRecordOutsidePayment),
            'mayAdjust' => $this->access->holds(PermissionKey::MoneyInvoiceAdjust),
            'mayCharge' => $this->access->holds(PermissionKey::MoneyInvoicePay),
            'chargeKey' => $this->keys->forForm($request, self::CHARGE_FORM),
        ])->render());
    }
}
