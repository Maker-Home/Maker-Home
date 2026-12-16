<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/payments/{paymentId}/provider-reference`: the form that gives the payment company's own id for
 * the charge of a payment the import brought (docs/design.md PAY-10, D217, setPaymentProviderReference),
 * which Check a charge on the card Refund from here opens in a modal, and which is a page of its own with
 * script off. It asks the charge's id, carries the payment's version tag, and, after a refusal, offers to
 * refund it at the company and record that here. It makes one call, the payment. Its press is
 * {@see SetProviderReference}, which sends a refusal back here.
 */
final readonly class ShowProviderReferenceForm
{
    /** The form's title. */
    public const string TITLE = 'Check a charge';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $paymentId  The payment's id, from the path.
     */
    public function __invoke(string $paymentId): Response
    {
        $this->access->token();
        $payment = $this->pool->readPayment($paymentId)->answer();
        if ($payment instanceof Refusal) {
            return $this->pages->refusedPage($payment, 'readPayment', self::TITLE);
        }

        return new Response($this->views->make('admin.money.payments.providerReference', ['payment' => $payment])->render());
    }
}
