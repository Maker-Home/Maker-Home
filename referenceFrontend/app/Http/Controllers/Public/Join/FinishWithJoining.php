<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\Purchase;
use App\ApiClient\PurchaseState;
use App\Enums\PageReason;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /join/purchases/{purchaseId}/done`: "Done", on the page of a joining paid, or paid and not given
 * (docs/design.md MEM-4, SEC-19). This browser forgets the joining and its checkouts at once, so the next
 * person at a shared computer cannot open its page, and goes to the plans. A joining still open is not
 * forgotten by it: the browser goes back to its page. A purchase this session did not start is the page
 * that says so.
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class FinishWithJoining
{
    /**
     * @param  JoiningPurchase  $joining  The purchase this session keeps, read with its secret.
     * @param  PurchaseSessions  $purchases  Forgets it.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private JoiningPurchase $joining,
        private PurchaseSessions $purchases,
        private UrlGenerator $urls,
    ) {}

    /**
     * Forget the joining.
     *
     * @param  Request  $request  The press.
     * @param  string  $purchaseId  The purchase's id.
     */
    public function __invoke(Request $request, string $purchaseId): RedirectResponse|Response
    {
        $kept = $this->joining->kept($purchaseId);
        if ($kept === null) {
            return $this->joining->notHere();
        }
        $page = JoinSteps::purchasePage($this->urls, $purchaseId);
        $purchase = $this->joining->read($kept);
        if ($purchase instanceof Purchase && ! in_array($purchase->state, [PurchaseState::Completed, PurchaseState::Unfulfilled], true)) {
            return new RedirectResponse($page, 303);
        }
        $this->purchases->forget($purchaseId, $page);

        return new RedirectResponse($this->urls->route('join', [], false), 303);
    }
}
