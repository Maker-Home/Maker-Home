<?php

declare(strict_types=1);

namespace App\Http\Controllers\Checkout;

use App\ApiClient\ApiClient;
use App\Contracts\RandomSource;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutSessions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /checkout/return`: where a payment company's own page sends the payer back after they went
 * through with it, one of the two fixed addresses the frontend's client holds (decision 23 of the phase 2
 * plan). The checkout is named by the `state` in the query, which must be one this browser's session
 * started, and never by the path. It is completed with the whole query it came back with, passed on
 * unread, and the browser goes on to the checkout page, which waits for the payment and says what came of
 * it. A `state` this session did not start is not found.
 */
final readonly class ReturnFromCheckout
{
    /** The query's field that names the checkout. */
    public const string STATE_FIELD = 'state';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CheckoutSessions  $checkouts  The checkouts this session started.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The checkout page.
     * @param  RandomSource  $random  The key the completion is sent once under.
     */
    public function __construct(
        private ApiClient $api,
        private CheckoutSessions $checkouts,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private RandomSource $random,
    ) {}

    /**
     * Complete the checkout the payer came back from.
     *
     * @param  Request  $request  The request, whose query the company's page gave.
     *
     * @throws NotFoundHttpException When no checkout of this session carries the state.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $state = $request->query->all()[self::STATE_FIELD] ?? null;
        $kept = is_string($state) ? $this->checkouts->findByReturnState($state) : null;
        if ($kept === null) {
            throw new NotFoundHttpException;
        }
        $entry = new \stdClass;
        foreach ($request->query->all() as $name => $value) {
            $entry->{$name} = $value;
        }

        return CompleteCheckout::complete($this->api, $this->refusals, $this->outcome, $request, $this->urls, $kept, $entry, bin2hex($this->random->bytes(16)));
    }
}
