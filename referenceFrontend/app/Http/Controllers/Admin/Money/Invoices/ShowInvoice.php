<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/invoices/{invoiceId}`: one invoice (docs/design.md PAY-5, PAY-19, ADM-1, W-15, readInvoice):
 * who pays it, where it came from and why, each line with its taxes, what voids and amounts waived took
 * off it, what was paid of it and given back, and what is still owed; the payments that paid it, each
 * leading to its page; and what it comes to. A holder of each permission is offered: Record a payment
 * made outside ({@see ShowRecordPayment}), Adjust on each line ({@see ShowAdjustInvoice}), and Charge the
 * saved card, an "are you sure" box that names the amount and the person ({@see ChargeInvoice}). Opened
 * from the list, it steps to the invoice before and after in that list, with its place and the total
 * (readInvoiceNeighbors, R526), reading the list's address from `from`, which it trusts only as the
 * address of this site's list ({@see InvoiceFilters::fromAddress()}). It makes one call, and two when
 * opened from the list.
 */
final readonly class ShowInvoice
{
    /** The charge's form on the page, as its refusal names it. */
    public const string CHARGE_FORM = 'charge';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the list's filters is in.
     * @param  IdempotencyKeys  $keys  The key the charge carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationTime $time,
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
        $list = InvoiceFilters::fromAddress(FormInput::query($request, InvoiceFilters::FROM));
        $neighbors = null;
        if ($list !== null) {
            $zone = $this->time->zone();
            $read = $this->api->readInvoiceNeighbors($invoiceId, $list->personId, $list->type, $list->state, InvoiceFilters::moment($list->raisedFrom, $zone),
                InvoiceFilters::moment($list->raisedBefore, $zone), $list->overdue);
            $neighbors = $read instanceof ListNeighbors ? $read : null;
        }
        $owes = $invoice->owed->amount > 0 && ! $invoice->broughtByImport;

        return new Response($this->views->make('admin.money.invoices.show', [
            'invoice' => $invoice,
            'list' => $list,
            'neighbors' => $neighbors,
            'mayRecordPayment' => $owes && $this->access->holds(PermissionKey::MoneyPaymentRecordOutside),
            'mayAdjust' => $this->access->holds(PermissionKey::MoneyInvoiceAdjust),
            'mayCharge' => $owes && $this->access->holds(PermissionKey::MoneyInvoicePay),
            'chargeKey' => $this->keys->forForm($request, self::CHARGE_FORM),
        ])->render());
    }
}
