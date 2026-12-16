<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/payments/{paymentId}/external-refund`: the form that records money given back outside the
 * system (docs/design.md PAY-10, PAY-11, W-15 step 4, W-16, recordExternalRefund): cash handed back, a
 * refund made in the payment company's own pages, or a chargeback the bank took that no report brought.
 * It asks how much, the day it went back, why, and, where the payment has one, the dispute it answers.
 * The payment's credit is given back first, then what it paid of its lines. The API asks a recent
 * reauthentication. It makes one call, the payment, whose read names the disputes it may answer as the
 * payment's page finds them. A modal shows it; it is a page of its own with script off.
 *
 * Opened from a task of the treasurer's list for a refund of a canceled session that was not made, it
 * holds the amount owed and the item's lines, which it sends as the refund's lines, so the amount comes
 * off those lines alone ({@see RefundOfItem}). It reads the payment's item first and keeps only the lines
 * the item names; where none is left it is the payment's plain form, with a notice that the refund is no
 * longer waiting.
 */
final readonly class ShowExternalRefundForm
{
    /** The form's name on its page. */
    public const string FORM = 'externalRefund';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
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
        $this->access->token();
        $payment = $this->pool->readPayment($paymentId)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPayment', 'Record a refund made outside');
        }

        $named = RefundOfItem::named($request);
        $fromItem = $named ? RefundOfItem::of($request, $payment, RefundOfItem::owedOf($this->api, $paymentId)) : null;

        return new Response($this->views->make('admin.money.payments.externalRefund', [
            'payment' => $payment,
            'upTo' => ShowPayment::leftToGiveBack($payment),
            'fromItem' => $fromItem,
            'itemGone' => $named && $fromItem === null,
            'disputes' => ShowPayment::disputesStoppingRefunds($payment),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
