<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\AcceptWaitlistOfferRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Payments\AmountShown;
use App\Support\Sessions\PricingLevelChoices;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sessions/{sessionId}/waitlistEntries/{sessionWaitlistEntryId}/purchases`: "Take the seat" offered to
 * the person signed in on a session's waiting list (docs/design.md EVT-31, `acceptWaitlistOffer`). The
 * server opens a purchase of the seat for them, which holds it, and from there it goes on as registering
 * with another card does ({@see RegisterForSession}): the purchase is kept in this browser's session
 * ({@see HeldPurchases}), and where there is something to pay the browser goes to the checkout page, which
 * comes back to the session's page once it is paid; where nothing is owed the purchase is completed and the
 * page says they are registered. Each call after the first carries a key made from the form's, so a press
 * sent again takes the seat once. A refusal, the offer run out among them, is drawn on the panel in the
 * server's words.
 *
 * Where the panel lists who is attending (the server's `yours.others`, docs/design.md EVT-3), the form
 * carries who was ticked: the person takes the seat themselves where they are ticked, and the others
 * ticked go as `attendeeIds`, each taking a seat at their own price in the same purchase; whom the person
 * may register is the server's to answer. Nobody ticked takes nothing, and the panel asks who is attending.
 *
 * The plugin chosen to pay through is checked against those offered now before the offer is taken
 * ({@see CheckoutStarts::checkChoice()}): taking it ends the place and holds the seat in a purchase, so a
 * choice no longer offered, or none where several are, takes nothing, and the panel is drawn again with
 * the ways offered now and the place as it stands.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class TakeWaitlistSeat
{
    /**
     * @param  ApiClient  $api  The API, with the person's token.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     * @param  HeldPurchases  $held  Where the purchase is kept.
     * @param  PayForSessionPurchase  $pay  The checkout of the seat.
     * @param  CheckoutStarts  $starts  The check of the plugin chosen.
     * @param  PortalPerson  $person  Who is signed in.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private HeldPurchases $held,
        private PayForSessionPurchase $pay,
        private CheckoutStarts $starts,
        private PortalPerson $person,
    ) {}

    /**
     * Take the seat.
     *
     * @param  Request  $request  The form: its idempotency key, and who is attending where the panel asked.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $sessionWaitlistEntryId  The place's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $sessionWaitlistEntryId): RedirectResponse
    {
        $backTo = $this->urls->route('sessions.show', ['sessionId' => $sessionId]);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $offered = $this->starts->offered($this->api);
        $choice = $this->starts->checkChoice($offered, $request);
        if ($choice !== null) {
            return $this->outcome->refused($request, $choice, 'listPaymentPlugins', MemberSide::WAITLIST_FORM, $backTo);
        }
        $token = $this->person->token();
        $ownId = $token instanceof CurrentToken ? $token->person->id : '';
        $coming = RegisterForSession::coming($request, $ownId);
        if ($coming === []) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, RegisterForSession::NOBODY, 'No one who may be registered was ticked.', ['who' => RegisterForSession::NOBODY], null, null, null, null, null, null, null, null, null, null, null, null)), 'acceptWaitlistOffer', MemberSide::WAITLIST_FORM, $backTo);
        }
        $attendeeIds = array_values(array_filter($coming, static fn (string $id): bool => $id !== $ownId));
        $started = $this->api->acceptWaitlistOffer($sessionWaitlistEntryId, new AcceptWaitlistOfferRequest(
            attends: in_array($ownId, $coming, true) ? Omitted::Field : false,
            attendeeIds: $attendeeIds === [] ? Omitted::Field : $attendeeIds,
            pricingLevelIds: PricingLevelChoices::sentFor($request->input(PricingLevelChoices::OF_FIELD), [...(in_array($ownId, $coming, true) ? [PricingLevelChoices::SELF] : []), ...$attendeeIds]) ?: Omitted::Field,
        ), $key);
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'acceptWaitlistOffer', MemberSide::WAITLIST_FORM, $backTo);
        }
        $purchase = $started->purchase;
        $this->held->keep($sessionId, $purchase->id, $started->secret, count($attendeeIds), null);
        // What is due once the buyer's credit comes off: above nothing it is paid, and otherwise completed (PAY-32).
        if ($purchase->amountDue->amount > 0) {
            $checkout = $this->pay->pay($request, $purchase->id, $started->secret, AmountShown::answered($purchase->amountDue), $this->urls->route('sessions.show', ['sessionId' => $sessionId], false), self::keyFor($key, 'checkout'), $offered);

            return is_string($checkout)
                ? new RedirectResponse($checkout, 303)
                : $this->outcome->refused($request, $checkout, 'startPurchaseCheckout', MemberSide::WAITLIST_FORM, $backTo);
        }
        // Completed from the purchase as the offer's taking answered it, with its version tag.
        $completed = $this->api->completePurchase($started->purchase->id, new CompletePurchaseRequest($started->secret), $started->purchase->etag, self::keyFor($key, 'completion'));
        if ($completed instanceof Refusal) {
            return $this->outcome->refused($request, $completed, 'completePurchase', MemberSide::WAITLIST_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, RegisterForSession::DONE);
    }

    /**
     * A key for a call that follows the form's press, made from the form's own key.
     *
     * @param  string  $key  The form's idempotency key.
     * @param  string  $call  Which call follows.
     */
    private static function keyFor(string $key, string $call): string
    {
        return substr(hash('sha256', $key.$call), 0, 32);
    }
}
