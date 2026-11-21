<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseState;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Purchases\DiscountCodeWords;
use App\Services\Purchases\DonationLine;
use App\Services\Purchases\DonationLinePart;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /join/purchases/{purchaseId}`: the page of one joining this browser started (docs/design.md MEM-4,
 * MEM-5, D243), drawn by where the purchase stands as `readPurchase` answers it:
 *
 * - **Open:** what is paid, line by line with each line's discounts and taxes by the server's words, and
 *   the total; while no payment is under way, the discount code (<x-discount-code>), whose Apply and Remove
 *   act in place and redraw what is paid and the button that pays ({@see self::PRICE}, {@see ApplyJoiningCode},
 *   {@see RemoveJoiningCode}); by when it must be finished, each agreement it
 *   asks, signed or with the way to its own page, and once all are signed one button that goes on to the
 *   checkout page, or, where nothing is to pay, one that finishes it. For a visitor it shows back the
 *   address the confirmation goes to, with
 *   "Change it", which lets this joining go and draws the form with the address put back
 *   ({@see ChangeJoiningAddress}). While payments ask a check, the button's form draws the check's
 *   widget ({@see ChallengePages}); while they cannot be taken, or ask a check this page cannot draw, it
 *   says so and draws no button. "Choose another plan" lets this
 *   joining go and goes back to the plans ({@see CancelJoining}).
 * - **Completed:** that they are a member now, that a link to set up their sign-in was sent where they
 *   were not signed in, to the address they typed, and what comes next: orientation, where the access card is given.
 * - **Expired or canceled:** that nothing was charged, and the way to start again on the same plan.
 * - **Unfulfilled:** that the payment was taken and the membership could not be started, in the server's
 *   words, and that the money is kept and an admin will be in touch.
 *
 * Completed or unfulfilled, it is drawn so for {@see self::DONE_SECONDS} from the first time it was,
 * and then forgotten with its checkouts, so the next person at a shared computer does not open it; "Done"
 * forgets it at once ({@see FinishWithJoining}). A purchase this session did not start is the page that
 * says so ({@see JoiningPurchase::notHere()}).
 */
final readonly class ShowJoining
{
    /** The name of the page's form, as its refusal names it. */
    public const string FORM = 'joining';

    /** The name of the discount code's forms, as their refusal names them. */
    public const string CODE_FORM = 'discountCode';

    /** The name of the donation line's forms, as their refusal names them. */
    public const string DONATION_FORM = 'donation';

    /**
     * What the discount code's and the donation's presses redraw: what is paid, the card with the button that
     * pays its total, and the forms of the address and of choosing another plan, so that every form drawn
     * with the purchase's version tag carries the one the change answered.
     */
    public const string PRICE = 'joinPrice joinPay joinEmail joinAnother';

    /** How long a joining paid, or paid and not given, is drawn as that from the first time, in seconds. */
    public const int DONE_SECONDS = 1800;

    /**
     * @param  ApiClient  $api  The API, for how public checkout stands.
     * @param  JoiningPurchase  $joining  The purchase, read with its secret.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the press sends once.
     * @param  Session  $session  What the last press left.
     * @param  PurchaseSessions  $purchases  Notes the first time it was drawn as done, and forgets it.
     * @param  ClockInterface  $clock  The time now.
     * @param  UrlGenerator  $urls  Its page, which its checkouts go back to.
     * @param  Factory  $views  Blade.
     * @param  DonationLine  $donations  The donations the page offers under the code.
     * @param  CheckoutStarts  $starts  The ways to pay the button that pays offers.
     */
    public function __construct(
        private ApiClient $api,
        private JoiningPurchase $joining,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private PurchaseSessions $purchases,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Factory $views,
        private DonationLine $donations,
        private CheckoutStarts $starts,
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
        if ($purchase instanceof Purchase && in_array($purchase->state, [PurchaseState::Completed, PurchaseState::Unfulfilled], true)) {
            $now = $this->clock->now()->getTimestamp();
            if ($kept->doneSince === null) {
                $this->purchases->keep($kept->doneAt($now));
            } elseif ($now - $kept->doneSince >= self::DONE_SECONDS) {
                $this->purchases->forget($kept->id, JoinSteps::purchasePage($this->urls, $kept->id));

                return $this->joining->notHere();
            }
        }
        $ready = $purchase instanceof Purchase && $purchase->state === PurchaseState::Open && JoinSteps::nextAgreement($purchase) === null;
        $faults = FormFaults::fromSession($this->session);
        $guard = $ready && $purchase->price->total->amount > 0 ? $this->api->readCheckoutState() : null;
        $challenge = ChallengePages::shown($request, $guard);
        $words = ChallengePages::words($guard, $challenge);
        // The button that pays is drawn where there is something to pay and payments can be taken: only then
        // are its ways to pay read, those offered for the purchase's checkoutUse.
        $drawn = $ready && $purchase->amountDue->amount > 0 && $guard !== null && ! $guard instanceof Refusal && $words === null;

        return new Response($this->views->make('public.join.purchase', [
            'purchase' => $purchase instanceof Purchase ? $purchase : null,
            'readRefusal' => $purchase instanceof Purchase ? null : $purchase,
            'onRecord' => $kept->onRecord,
            'email' => $kept->email,
            'showsAddress' => JoiningPurchase::showsAddress($kept),
            'ready' => $ready,
            'guardWords' => $words,
            'challenge' => $challenge,
            'guardRefusal' => $guard instanceof Refusal ? $this->refusals->forPerson($guard, 'readCheckoutState') : null,
            'faults' => $faults,
            'form' => self::FORM,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'codeOpen' => $purchase instanceof Purchase && $purchase->state === PurchaseState::Open && ! $purchase->paymentUnderWay,
            'codeAction' => $this->urls->route('join.discountCode', ['purchaseId' => $kept->id], false),
            'codeRefusal' => $faults->refusalFor(self::CODE_FORM),
            'codeDone' => DiscountCodeWords::doneOf($faults->done),
            'codeKey' => $this->keys->forForm($request, self::CODE_FORM),
            'donation' => $this->donationLine($request, $purchase, $faults),
            'payChoice' => $drawn ? $this->starts->offered($this->api)->choice($purchase->checkoutUse, $purchase->savesMethod) : PaymentChoice::none(),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * The donation line under the code (docs/design.md PAY-18), while the joining is open and no payment
     * is under way and a donation is offered; null otherwise.
     *
     * @param  Request  $request  The request, for the key of its forms.
     * @param  Purchase|ShownRefusal  $purchase  The purchase, or the refusal of its read.
     * @param  FormFaults  $faults  What the last press left.
     */
    private function donationLine(Request $request, Purchase|ShownRefusal $purchase, FormFaults $faults): ?DonationLinePart
    {
        if (! $purchase instanceof Purchase || $purchase->state !== PurchaseState::Open || $purchase->paymentUnderWay) {
            return null;
        }
        $offered = $this->donations->choices();

        return $offered === [] ? null : new DonationLinePart(
            $this->urls->route('join.donation', ['purchaseId' => $purchase->id], false),
            $offered,
            null,
            DonationLine::given($purchase->price->lines),
            $this->keys->forForm($request, self::DONATION_FORM),
            $faults->refusalFor(self::DONATION_FORM),
        );
    }
}
