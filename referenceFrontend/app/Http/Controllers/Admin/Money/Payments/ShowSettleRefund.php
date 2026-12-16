<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/refund-orders/{refundOrderId}/settle`: the form that settles a stuck refund by hand
 * (docs/design.md PAY-10, PAY-16, W-15, settleRefundByHand): the admin, having looked at the payment
 * company's own records, states that the money was given back, with the company's id for the refund and
 * the day, or that nothing was. Its title names the amount and the person. The API asks a
 * recent reauthentication. It makes one call, the order. A modal shows it; it is a page of its own
 * with script off.
 */
final readonly class ShowSettleRefund
{
    /** The form's name on its page. */
    public const string FORM = 'settleRefund';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private IdempotencyKeys $keys,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $refundOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $refundOrderId): Response
    {
        $this->access->token();
        $order = $this->pool->readRefundOrder($refundOrderId)->answer();
        if ($order instanceof Refusal) {
            return $this->pages->refusedPage($order, 'readRefundOrder', 'Settle the refund manually');
        }

        return new Response($this->views->make('admin.money.payments.settleRefund', [
            'order' => $order,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
