<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseState;
use App\Http\Controllers\Portal\Registrations\OptionPayments;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /optionPayment/{purchaseId}`: the page that pays for a dearer option on the person's own phone
 * (docs/design.md EVT-44, PAY-24, `readPurchase`): what the change is for and what it costs, and Pay, which
 * goes on to the checkout page and comes back here. Once it is paid, it says the option is changed; where it
 * ran out or was let go, it says to ask again. Where this browser keeps no secret for the purchase, it says
 * to scan the code again. A sign-in is asked first.
 */
final readonly class ShowOptionPayment
{
    /** The page's title. */
    public const string TITLE = 'Pay for the change';

    /** The name of the form, for a refusal shown on it. */
    public const string FORM = 'payOption';

    /** The form's field that carries back the total the page drew ({@see AmountShown}). */
    public const string SHOWN = 'shownTotal';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OptionPayments  $payments  The purchase's secret.
     * @param  IdempotencyKeys  $keys  The key the press sends once.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OptionPayments $payments,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $purchaseId  The purchase, from the path.
     */
    public function __invoke(Request $request, string $purchaseId): Response
    {
        $secret = $this->payments->secretOf($purchaseId);
        $purchase = $secret === null ? null : $this->api->readPurchase($purchaseId, $secret);

        return new Response($this->views->make('public.registrations.optionPayment', [
            'purchase' => $purchase instanceof Purchase ? $purchase : null,
            'state' => $purchase instanceof Purchase ? ($purchase->state instanceof PurchaseState ? $purchase->state : PurchaseState::tryFrom($purchase->state)) : null,
            'shown' => $purchase instanceof Purchase ? AmountShown::field($purchase->amountDue) : null,
            'faults' => FormFaults::fromSession($this->session),
            'key' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
