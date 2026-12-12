<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Checkout\CheckoutWait;
use App\Services\Portal\PortalResponses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/payments/charges/{chargeId}`: what came of a charge to the member's saved card (docs/design.md
 * D222, PAY-16, `readCharge`). The page reads the charge a few times, a moment apart, and says whether it
 * went through, and why not in plain words; while it is still not settled it says so with a link that
 * checks again, which public/assets/parts.js reads again by itself. Reading never charges again. A charge
 * of someone else's is answered by the API as not found.
 */
final readonly class ShowCharge
{
    /** The page's title. */
    public const string TITLE = 'Your payment';

    /** How many seconds the page waits before checking a charge that is not settled again. */
    public const int CHECK_AGAIN_SECONDS = 3;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiClient  $api  The API.
     * @param  CheckoutWait  $wait  The wait for the charge to settle.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiClient $api,
        private CheckoutWait $wait,
        private PortalResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $chargeId  The charge's id.
     */
    public function __invoke(string $chargeId): Response
    {
        $this->access->token();
        $charge = $this->wait->charge($this->api, $chargeId);
        if ($charge instanceof Refusal) {
            return $this->responses->refusedPage($charge, 'readCharge', self::TITLE);
        }

        return new Response($this->views->make('portal.payments.charge', [
            'charge' => $charge,
            'checkAgainSeconds' => self::CHECK_AGAIN_SECONDS,
        ])->render());
    }
}
