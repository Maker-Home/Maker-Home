<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiPool;
use App\ApiClient\ChargeInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\PaymentIncludes;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/charges/{chargeId}`: one charge of a person's money (PAY-16, ADM-1, readCharge):
 * whose, how much, what it pays, where it stands and, once settled, the payment it made or why it failed.
 * It is the page an admin waits on after charging a saved card, and reads again until the charge
 * settles; and the page where a charge stuck at the payment company, or one a later report of the
 * payment company contradicts, is settled by hand ({@see ShowSettleCharge}).
 *
 * The charge has no field of its own, so its page stands under the record head with no Save: Settle
 * manually stands in More. Opened from the list of stuck charges, whose address its link carries
 * ({@see StuckChargeList}), it steps through the list (readChargeNeighbors). Opened from another page of the
 * site, as an invoice or a payment, Back alone leads there, its address kept ({@see OpenedFrom}); opened
 * any other way, Back alone leads to the payments.
 */
final readonly class ShowCharge
{
    /** The parts Settle manually redraws once it is saved (public/assets/parts.js): every part, the head first. */
    public const string HEAD = 'chargeHead chargeActs chargeFacts';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The payments, for Back alone.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the address it was opened from in `from`.
     * @param  string  $chargeId  The charge's id, from the path.
     */
    public function __invoke(Request $request, string $chargeId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $charge = $this->pool->readCharge($chargeId, ChargeInclude::Lines->value)->answer();
        if ($charge instanceof Refusal) {
            return $this->pages->refusedPage($charge, 'readCharge', 'Charge');
        }
        $lines = PaymentIncludes::chargeLines($this->pool, $charge);
        if ($lines instanceof Refusal) {
            return $this->pages->refusedPage($lines, 'listChargeLines', 'Charge');
        }
        $steps = $this->stepping->steps($request, StuckChargeList::ROUTE, StuckChargeList::OPERATION, $chargeId, 'admin.charges.show', 'chargeId');

        return new Response($this->views->make('admin.money.payments.charge', [
            'charge' => $charge,
            'lines' => $lines,
            'needsSettling' => $charge->stuck || $charge->reportedOutcome !== null,
            'steps' => $steps ?? OpenedFrom::backAlone($request, $this->urls->route(PaymentList::ROUTE), ShowPayment::BACK_TO),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
