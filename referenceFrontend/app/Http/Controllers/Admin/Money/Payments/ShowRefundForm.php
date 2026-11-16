<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\LedgerPaidLine;
use App\ApiClient\LedgerPayment;
use App\ApiClient\Money;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/payments/{paymentId}/refund`: the first step of a refund (docs/design.md PAY-10, W-15
 * step 2, W-123 step 3, orderRefund): the amount, whole or part, why, and where the admin chooses, what
 * goes back of each line the payment paid. For a refund that may give back the whole of a term's dues
 * it asks whether the member's paid-through day moves back, with no chosen (D223). Nothing moves on
 * this step: the next page names the amount and the person, and the money goes back only once that is
 * confirmed ({@see ShowRefundOrder}). A payment waiting for the treasurer's decision paid no line, so
 * its refund is of its credit alone, and the form asks only the amount and why.
 *
 * The receipt names each line's words and invoice but not its type, so the form reads each invoice the
 * payment paid, to know which lines are a membership's dues: it makes one call for the payment and one
 * for each invoice it paid, which is one for nearly every payment. A modal shows it; it is a page of
 * its own with script off.
 */
final readonly class ShowRefundForm
{
    /** The form's name on its page. */
    public const string FORM = 'refund';

    /**
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The key the order carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(Request $request, string $paymentId): Response
    {
        $payment = $this->api->readPayment($paymentId);
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPayment', 'Refund');
        }
        $dues = [];
        if (! $payment->awaitingDecision) {
            $dues = $this->duesLines($payment);
            if ($dues instanceof Refusal) {
                return $this->pages->refusedPage($dues, 'readInvoice', 'Refund');
            }
        }

        return new Response($this->views->make('admin.money.payments.refund', [
            'payment' => $payment,
            'upTo' => self::upTo($payment),
            'dues' => $dues,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }

    /**
     * The most a refund may give back: what is left of the credit of a payment waiting for a decision,
     * and otherwise what its refunds have not given back yet.
     *
     * @param  LedgerPayment  $payment  The payment.
     */
    public static function upTo(LedgerPayment $payment): Money
    {
        return $payment->awaitingDecision ? $payment->leftAsCredit : ShowPayment::leftToGiveBack($payment);
    }

    /**
     * The lines the payment paid that are a membership's dues, each read on its invoice.
     *
     * @param  LedgerPayment  $payment  The payment.
     * @return list<string>|Refusal The ids of those lines; the API's refusal of an invoice's read.
     */
    private function duesLines(LedgerPayment $payment): array|Refusal
    {
        $invoiceIds = array_values(array_unique(array_map(static fn (LedgerPaidLine $paid): string => $paid->invoiceId, $payment->paidLines)));
        $dues = [];
        foreach ($invoiceIds as $invoiceId) {
            $invoice = $this->api->readInvoice($invoiceId);
            if ($invoice instanceof Refusal) {
                return $invoice;
            }
            foreach ($invoice->lines as $line) {
                if ($line->type === InvoiceLineType::MembershipTerm) {
                    $dues[] = $line->id;
                }
            }
        }

        return $dues;
    }
}
