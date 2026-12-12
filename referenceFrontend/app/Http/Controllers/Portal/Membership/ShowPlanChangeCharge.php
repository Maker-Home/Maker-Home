<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\PaymentsChargeState;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Checkout\CheckoutWait;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Portal\StatusWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/membership/charges/{chargeId}`: what came of the payment for a change of plan (docs/design.md
 * MEM-7, PAY-40, `readCharge`). The page reads the charge a few times, a moment apart ({@see CheckoutWait}). Paid,
 * it says "Your plan is now Family", with the plan as the member's record now gives it; not paid, it says why in
 * plain words and that the plan has not changed; still waiting, it says so with a link that checks again, which
 * public/assets/parts.js reads again by itself. Reading never charges again. A charge of someone else's is
 * answered by the API as not found.
 */
final readonly class ShowPlanChangeCharge
{
    /** The page's title. */
    public const string TITLE = 'Your payment';

    /** How many seconds the page waits before checking a charge that is not settled again. */
    public const int CHECK_AGAIN_SECONDS = 3;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiClient  $api  The API.
     * @param  CheckoutWait  $wait  The wait for the charge to settle.
     * @param  PortalPerson  $person  Who is signed in, and their plan now.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiClient $api,
        private CheckoutWait $wait,
        private PortalPerson $person,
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
        $plan = null;
        if ($charge->state === PaymentsChargeState::Succeeded) {
            $memberships = $this->person->memberships();
            $plan = is_array($memberships) ? StatusWords::told($memberships)?->plan->name : null;
        }

        return new Response($this->views->make('portal.membership.planCharge', [
            'charge' => $charge,
            'plan' => $plan,
            'checkAgainSeconds' => self::CHECK_AGAIN_SECONDS,
        ])->render());
    }
}
