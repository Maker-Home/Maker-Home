<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutGuardState;
use App\ApiClient\CheckoutState;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseState;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutWords;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /join/purchases/{purchaseId}`: the page of one joining this browser started (docs/design.md MEM-4,
 * MEM-5, D243), drawn by where the purchase stands as `readPurchase` answers it:
 *
 * - **Open:** what is paid, line by line with the total, by when it must be finished, each agreement it
 *   asks, signed or with the way to its own page, and once all are signed one button that goes on to the
 *   checkout page, or, where nothing is to pay, one that finishes it. While payments cannot be taken, or
 *   ask a check this site cannot show, it says so and draws no button. "Choose another plan" lets this
 *   joining go and goes back to the plans ({@see CancelJoining}).
 * - **Completed:** that they are a member now, that a link to set up their sign-in was sent where they
 *   were not signed in, to the address they typed, and what comes next: orientation, where the access card is given.
 * - **Expired or canceled:** that nothing was charged, and the way to start again on the same plan.
 * - **Unfulfilled:** that the payment was taken and the membership could not be started, in the server's
 *   words, and that the money is kept and an admin will be in touch.
 *
 * A purchase this session did not start is the page that says so ({@see JoiningPurchase::notHere()}).
 */
final readonly class ShowJoining
{
    /** The name of the page's form, as its refusal names it. */
    public const string FORM = 'joining';

    /**
     * @param  ApiClient  $api  The API, for how public checkout stands.
     * @param  JoiningPurchase  $joining  The purchase, read with its secret.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the press sends once.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a press refused.
     * @param  string  $purchaseId  The purchase's id.
     */
    public function __invoke(Request $request, string $purchaseId): Response
    {
        $kept = $this->joining->kept($purchaseId);
        $purchase = $kept === null ? null : $this->joining->read($kept);
        if ($kept === null || $purchase === null) {
            return $this->joining->notHere();
        }
        $ready = $purchase instanceof Purchase && $purchase->state === PurchaseState::Open && JoinSteps::nextAgreement($purchase) === null;
        $guard = $ready && $purchase->price->total->amount > 0 ? $this->api->readCheckoutState() : null;

        return new Response($this->views->make('public.join.purchase', [
            'purchase' => $purchase instanceof Purchase ? $purchase : null,
            'readRefusal' => $purchase instanceof Purchase ? null : $purchase,
            'onRecord' => $kept->onRecord,
            'email' => $kept->email,
            'ready' => $ready,
            'guardWords' => match (true) {
                ! $guard instanceof CheckoutState => null,
                $guard->state === CheckoutGuardState::Paused => CheckoutWords::PAUSED,
                $guard->state === CheckoutGuardState::Challenged => CheckoutWords::CHALLENGED,
                default => null,
            },
            'guardRefusal' => $guard instanceof Refusal ? $this->refusals->forPerson($guard, 'readCheckoutState') : null,
            'faults' => FormFaults::fromSession($this->session),
            'form' => self::FORM,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
