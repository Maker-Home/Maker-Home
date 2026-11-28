<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\PayInvoiceWithSavedMethodRequest;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use App\Support\Admin\Relationships;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/invoices/{invoiceId}/charge`: charge what the invoice still owes to its payer's saved
 * card (docs/design.md PAY-19, PAY-16, D197, D268, payInvoiceWithSavedMethod), the second step after an
 * invoice is raised by hand, from the "are you sure" box on its page, which names the amount and the
 * person. The payer's credit is spent first (PAY-32): the box names what the card is charged, the invoice's
 * `amountDue`, and the press carries it back as `expectedTotal` ({@see AmountShown}), so the card is charged
 * only that or the press is refused in the API's words. The charge is carried out afterwards, so the browser
 * goes on to the charge's page, which says where it stands and is read again until it settles; where the
 * credit paid it all, no charge is made, and the browser goes back to the invoice, which says so. The API asks an admin a recent reauthentication,
 * so the dialog may be drawn over the invoice's page; a role that may not charge for this matter is
 * refused in the API's words, beside the box.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words. A person known not to be allowed to charge the invoice, whose box is
 * drawn disabled, is refused here before anything is sent, where the press is posted anyway; the invoice is
 * read for its payer only where the person holds no permission to charge every invoice. Back on the
 * invoice's page, as it was opened, the Referer's query kept ({@see RefererPage}), so its way back and
 * stepping stay.
 */
#[AnswersWith(PageReason::Payment)]
final readonly class ChargeInvoice
{
    /** The form's field that carries back the amount the box named for the card ({@see AmountShown}). */
    public const string SHOWN = 'shown';

    /** What the invoice's page says where the payer's credit paid it in full. */
    public const string PAID_WITH_CREDIT = 'Paid with the payer\'s credit. Nothing was charged to the card.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The invoice's and the charge's pages.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with its idempotency key.
     * @param  string  $invoiceId  The invoice's id, from the path.
     */
    public function __invoke(Request $request, string $invoiceId): RedirectResponse
    {
        $page = $this->urls->route('admin.invoices.show', ['invoiceId' => $invoiceId]);
        $backTo = RefererPage::at($request, $page) ?? $page;
        if ($this->knownNotToCharge($invoiceId)) {
            return $this->outcome->notPermitted($request, ShowInvoice::CHARGE_FORM, $backTo);
        }
        // The amount the box named, sent as it is: a form that carries none is drawn again, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, self::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'payInvoiceWithSavedMethod', ShowInvoice::CHARGE_FORM, $backTo);
        }
        $paid = $this->api->payInvoiceWithSavedMethod($invoiceId, new PayInvoiceWithSavedMethodRequest($shown), MoneyForms::key($request), $etag);
        if ($paid instanceof Refusal) {
            return $this->outcome->refused($request, $paid, 'payInvoiceWithSavedMethod', ShowInvoice::CHARGE_FORM, $backTo, ['invoiceId' => $invoiceId]);
        }
        if ($paid->charge === null) {
            return $this->outcome->done($request, $backTo, self::PAID_WITH_CREDIT);
        }

        // The charge's page goes back to the invoice, as it was opened.
        $charge = OpenedFrom::on($request, $this->urls->route('admin.charges.show', ['chargeId' => $paid->charge->id]), $this->urls->route('admin.invoices.show', ['invoiceId' => $invoiceId], false));

        return $this->outcome->done($request, $charge,
            'The saved card is being charged. This page says when the payment company has answered.');
    }

    /**
     * Whether the person is known not to be allowed to charge the invoice, as its page draws the box: by no
     * permission for every invoice, and not as its payer, where the operation is built in for them; the
     * invoice is read only for the second. Where the token in use could not be read nothing is known, and
     * the press is sent for the server to answer.
     *
     * @param  string  $invoiceId  The invoice's id.
     */
    private function knownNotToCharge(string $invoiceId): bool
    {
        if (! $this->access->knownNotPermitted('payInvoiceWithSavedMethod')) {
            return false;
        }
        $invoice = $this->api->readInvoice($invoiceId);

        return ! $invoice instanceof Refusal && $this->access->knownNotPermitted('payInvoiceWithSavedMethod', Relationships::named($this->access->id(), [Relationship::Own->value => [$invoice->payer->id]]));
    }
}
