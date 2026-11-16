<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Money\PaymentDisputes;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/payments/{paymentId}/outsideRefund`: the form that records money given back outside the
 * system (docs/design.md PAY-10, PAY-11, W-15 step 4, W-16, recordOutsideRefund): cash handed back, a
 * refund made in the payment company's own pages, or a chargeback the bank took that no report brought.
 * It asks how much, the day it went back, why, and, where the payment has one, the dispute it answers.
 * The payment's credit is given back first, then what it paid of its lines. The API asks a recent
 * reauthentication. It makes two calls, as the payment's page does: the payment and the open disputes,
 * which name the disputes it may answer. A modal shows it; it is a page of its own with script off.
 */
final readonly class ShowOutsideRefundForm
{
    /** The form's name on its page. */
    public const string FORM = 'outsideRefund';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PaymentDisputes  $disputes  The disputes the refund may answer.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PaymentDisputes $disputes,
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
            return $this->pages->refusedPage($payment, 'readPayment', 'Record a refund made outside');
        }

        return new Response($this->views->make('admin.money.payments.outsideRefund', [
            'payment' => $payment,
            'upTo' => ShowPayment::leftToGiveBack($payment),
            'disputes' => $this->disputes->stoppingRefunds($payment),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
