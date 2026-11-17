<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\PaymentsChargeState;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\CheckoutWait;
use App\Services\Checkout\CheckoutWords;
use App\Services\Portal\PortalAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/store/charges/{chargeId}`: what came of the charge for an item just bought or a gift just
 * given (docs/design.md POR-20, SVC-2, W-20, `readCharge`). The page reads the charge a few times, a
 * moment apart ({@see CheckoutWait}). Paid, the browser goes back to the Store with a line that says so,
 * where a recurring one stands under Recurring and one paid once holds nothing. Not paid, it says why in
 * plain words, and the item was not bought. While it is still not settled it says so with a link that
 * checks again, which public/assets/checkAgain.js follows by itself. Reading never charges again. A
 * charge of someone else's is answered by the API as not found.
 */
final readonly class ShowStoreCharge
{
    /** The page's title. */
    public const string TITLE = 'Your payment';

    /** How many seconds the page waits before checking a charge that is not settled again. */
    public const int CHECK_AGAIN_SECONDS = 3;

    /** What the Store says once the charge went through. */
    public const string PAID = 'Paid. Thank you. Your receipt is on your Payments page.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CheckoutWait  $wait  The wait for the charge to settle.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  FormOutcome  $outcome  Back to the Store, with the line that says it is paid.
     * @param  UrlGenerator  $urls  The Store.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CheckoutWait $wait,
        private PortalAnswers $answers,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page, or the Store once it is paid.
     *
     * @param  Request  $request  The request.
     * @param  string  $chargeId  The charge's id.
     */
    public function __invoke(Request $request, string $chargeId): Response|RedirectResponse
    {
        $charge = $this->wait->charge($this->api, $chargeId);
        if ($charge instanceof Refusal) {
            return $this->answers->refusedPage($charge, 'readCharge', self::TITLE);
        }
        if ($charge->state === PaymentsChargeState::Succeeded) {
            return $this->outcome->done($request, $this->urls->route('portal.store', [], false), self::PAID);
        }

        return new Response($this->views->make('portal.store.charge', [
            'charge' => $charge,
            'checkAgainSeconds' => self::CHECK_AGAIN_SECONDS,
            'failure' => $charge->state === PaymentsChargeState::Failed ? CheckoutWords::failed($charge->failureReason) : CheckoutWords::NOT_TAKEN,
        ])->render());
    }
}
