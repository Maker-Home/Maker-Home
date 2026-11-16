<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Checkout\CheckoutWait;
use App\Services\Portal\PortalAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/services/charges/{chargeId}`: what came of the charge for a service just taken
 * (docs/design.md SVC-2, W-20, `readCharge`). The page reads the charge a few times, a moment apart
 * ({@see CheckoutWait}), and says whether it went through, and why not in plain words, in which case the
 * service was not taken; while it is still not settled it says so with a link that checks again, which
 * public/assets/checkAgain.js follows by itself. Reading never charges again. Each leads back to the
 * Services page, which shows what the member holds. A charge of someone else's is answered by the API as
 * not found.
 */
final readonly class ShowServiceCharge
{
    /** The page's title. */
    public const string TITLE = 'Your payment';

    /** How many seconds the page waits before checking a charge that is not settled again. */
    public const int CHECK_AGAIN_SECONDS = 3;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CheckoutWait  $wait  The wait for the charge to settle.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CheckoutWait $wait,
        private PortalAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $chargeId  The charge's id.
     */
    public function __invoke(string $chargeId): Response
    {
        $charge = $this->wait->charge($this->api, $chargeId);
        if ($charge instanceof Refusal) {
            return $this->answers->refusedPage($charge, 'readCharge', self::TITLE);
        }

        return new Response($this->views->make('portal.services.charge', [
            'charge' => $charge,
            'checkAgainSeconds' => self::CHECK_AGAIN_SECONDS,
        ])->render());
    }
}
