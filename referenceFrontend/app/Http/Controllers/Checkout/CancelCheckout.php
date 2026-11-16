<?php

declare(strict_types=1);

namespace App\Http\Controllers\Checkout;

use App\Services\Checkout\CheckoutSessions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /checkout/cancel`: where a payment company's own page sends the payer back after they turned back,
 * the second of the two fixed addresses (decision 23 of the phase 2 plan). Nothing is completed: the
 * browser goes back to the checkout page, still open, which says nothing was paid and offers the company's
 * page again. The checkout is named by the `state` in the query, which must be one this browser's session
 * started.
 */
final readonly class CancelCheckout
{
    /**
     * @param  CheckoutSessions  $checkouts  The checkouts this session started.
     * @param  Session  $session  The note for the checkout page.
     * @param  UrlGenerator  $urls  The checkout page.
     */
    public function __construct(
        private CheckoutSessions $checkouts,
        private Session $session,
        private UrlGenerator $urls,
    ) {}

    /**
     * Back to the checkout page.
     *
     * @param  Request  $request  The request, whose query names the checkout.
     *
     * @throws NotFoundHttpException When no checkout of this session carries the state.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $state = $request->query->all()[ReturnFromCheckout::STATE_FIELD] ?? null;
        $kept = is_string($state) ? $this->checkouts->findByReturnState($state) : null;
        if ($kept === null) {
            throw new NotFoundHttpException;
        }
        $this->session->flash(ShowCheckout::TURNED_BACK, true);

        return new RedirectResponse($this->urls->route('checkout.show', ['checkoutId' => $kept->id], false), 303);
    }
}
