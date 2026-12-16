<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\PayInvoiceWithSavedMethodRequest;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use App\Support\Payments\AmountShown;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/payments/invoices/{invoiceId}/saved-method-charges`: pay one of the member's own invoices
 * with their saved card (docs/design.md POR-6, PAY-16, PAY-32, D222, `payInvoiceWithSavedMethod`). Their
 * credit is spent first, and the form carries back the amount the page drew for the card, the invoice's
 * `amountDue`, as `expectedTotal` ({@see AmountShown}), which every press sends, so the card is charged only what the page showed: where
 * the server's figure has changed, it is refused in its words and nothing is charged. The charge is
 * ordered and carried out by a worker, so the browser goes on to the charge's page, which waits for it and
 * says what came of it before the person moves on; where their credit paid it all, no charge is made, and the
 * browser goes back to the page the form was on, the Billing page or the invoice's own, which says so; a
 * refusal goes back there too. The form's key is sent once: a second press, and an
 * invoice a charge is already paying, are answered with that charge and charge nothing more.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class PayWithSavedMethod
{
    /** The form's field that carries back the amount the page drew for the card ({@see AmountShown}). */
    public const string SHOWN = 'shown';

    /** What the Billing page says where the member's credit paid the invoice in full. */
    public const string PAID_WITH_CREDIT = 'Invoice paid';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is paying.
     * @param  FormOutcome  $outcome  Back to the Billing page with a refusal.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Order the charge.
     *
     * @param  Request  $request  The form.
     * @param  string  $invoiceId  The invoice's id.
     */
    public function __invoke(Request $request, string $invoiceId): RedirectResponse
    {
        $backTo = PaymentForms::backTo($request, $this->urls, $invoiceId);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowPayments::savedMethodPayForm($invoiceId), $backTo);
        }
        // The amount the page drew, sent as it is: a form that carries none is drawn again, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, self::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'payInvoiceWithSavedMethod', ShowPayments::savedMethodPayForm($invoiceId), $backTo);
        }
        $paid = $this->api->payInvoiceWithSavedMethod($invoiceId, new PayInvoiceWithSavedMethodRequest($shown), PaymentForms::keyOf($request, $this->keys), $etag);
        if ($paid instanceof Refusal) {
            return $this->outcome->refused($request, $paid, 'payInvoiceWithSavedMethod', ShowPayments::savedMethodPayForm($invoiceId), $backTo, ['invoiceId' => $invoiceId]);
        }
        if ($paid->charge === null) {
            return $this->outcome->done($request, $backTo, self::PAID_WITH_CREDIT);
        }

        return new RedirectResponse($this->urls->route('portal.payments.charge', ['chargeId' => $paid->charge->id], false), 303);
    }
}
