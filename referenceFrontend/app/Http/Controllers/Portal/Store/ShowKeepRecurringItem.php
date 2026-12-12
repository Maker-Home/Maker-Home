<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\PaymentsSavedMethodList;
use App\ApiClient\RecurringItem;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Payments\AmountShown;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/store/recurring/{recurringItemId}/renewal`: Keep it, for a recurring item of the member's
 * that was included with their plan and is no longer (docs/design.md SVC-8, SVC-11, `readRecurringItem`).
 * The card Recurring opens it in a modal, and it is a page of its own with script off. It draws what the
 * server says renewing it now would charge the member (`yours.renewal`): the item, its unit and the days it
 * would be kept, and one press that charges the amount the server answers, or charges nothing. The form
 * carries that amount back ({@see AmountShown}), and the server charges it or refuses. A member with no saved
 * card who would be charged is offered Save a card first (`listPersonPaymentMethods`, {@see SaveCardToKeep}).
 * Where the server answers no renewal for the member, the press is drawn disabled with a sentence that says
 * who can keep it, where someone else pays for it ({@see self::none()}). The form carries the page the card
 * was drawn on ({@see RecurringPage}) and an idempotency key
 * ({@see IdempotencyKeys}), which stays the same after an answer whose outcome is not known. A recurring item
 * of someone else's is answered by the API as one that does not exist.
 */
final readonly class ShowKeepRecurringItem
{
    /** The page's title. */
    public const string TITLE = 'Keep it';

    /** The form's field that carries back the total the page drew from the renewal ({@see AmountShown}). */
    public const string SHOWN = 'shownTotal';

    /** What the page says where the server answers no renewal for a member who pays for it themselves. */
    public const string NOT_NOW = 'You can\'t keep this now. Try again later.';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is asking.
     * @param  RefusalsForPeople  $refusals  A refusal of the saved cards as a person reads it.
     * @param  PortalResponses  $responses  The page when the API refuses the recurring item.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last sending of the form left.
     * @param  UrlGenerator  $urls  The page Cancel goes back to.
     * @param  Factory  $views  Blade.
     * @param  CheckoutStarts  $starts  The ways to pay Save a card offers.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page the card was drawn on and what the last sending left.
     * @param  string  $recurringItemId  The recurring item's id, from the path.
     */
    public function __invoke(Request $request, string $recurringItemId): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $holding = $this->pool->readRecurringItem($recurringItemId)->answer();
        if ($holding instanceof Refusal) {
            return $this->responses->refusedPage($holding, 'readRecurringItem', self::TITLE);
        }
        $from = RecurringPage::tryFrom(FormInput::query($request, RecurringPage::FIELD) ?? '') ?? RecurringPage::Store;
        $renewal = $holding->yours?->renewal;
        // A card is asked only where the card is charged: the renewal charges, and the credit leaves something to pay.
        $methods = $renewal !== null && $renewal->charges && $renewal->amountDue->amount > 0 ? $this->pool->listPersonPaymentMethods($token->person->id)->answer() : null;

        return new Response($this->views->make('portal.store.keep', [
            'holding' => $holding,
            'renewal' => $renewal,
            'none' => self::none($holding, $token->person->id),
            'shown' => $renewal === null ? null : AmountShown::field($renewal->amountDue),
            'method' => $methods instanceof PaymentsSavedMethodList ? ($methods->items[0] ?? null) : null,
            'methodsRefused' => $methods instanceof Refusal ? $this->refusals->forPerson($methods, 'listPersonPaymentMethods') : null,
            'from' => $from,
            'back' => $this->urls->route($from->route()),
            'faults' => FormFaults::fromSession($this->session),
            'keepKey' => $this->keys->forForm($request, KeepRecurringItem::FORM),
            // Save a card is drawn where the renewal charges a card and none is saved: only then are its ways to pay read.
            'saveChoice' => $methods instanceof PaymentsSavedMethodList && $methods->items === [] ? $this->starts->offered($this->api)->choice(PaymentPluginUse::RecurringCharges, true) : PaymentChoice::none(),
        ])->render());
    }

    /**
     * What the page says where the server answers no renewal for the member: who can keep it, where
     * someone else pays for it, and otherwise that they cannot keep it now.
     *
     * @param  RecurringItem  $holding  The recurring item, as the server answers it.
     * @param  string  $personId  Who is asking.
     */
    public static function none(RecurringItem $holding, string $personId): string
    {
        if ($holding->payer !== null && $holding->payer->id !== $personId) {
            return $holding->payer->name.' pays for this, so only they can keep it. Ask them to keep it from their Store.';
        }

        return self::NOT_NOW;
    }
}
