<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\ItemPrice;
use App\ApiClient\Money;
use App\ApiClient\Omitted;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\PreviewItemTakeRequest;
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
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/store/{itemId}/prices/{itemPriceId}`: buying an item, or giving to a donation, at one of
 * its prices, with what is charged shown before the press (docs/design.md POR-20, PAY-18, SVC-2, SVC-3,
 * W-20): the item and its price (`readItem`), what buying it now charges, the tax where it is more than
 * nothing (PAY-65) and, for a recurring price, for which days (`previewItemTake`, which writes nothing), and the member's saved card
 * (`listPersonPaymentMethods`). Three calls. Where the giver chooses the amount, it comes in the query as
 * `amount`, in minor units, as the Store's form sent it ({@see ShowGiveAmount}). With a saved card, one
 * press buys it and charges that card; with none, a press saves a card at the checkout page, which comes
 * back here; one that charges nothing needs no card. Where no unit is free, or the API refuses, the page
 * says so in the server's words and offers no press. The form carries an idempotency key
 * ({@see IdempotencyKeys}), so a second press buys it once.
 */
final readonly class ShowBuyItem
{
    /** The page's title. */
    public const string TITLE = 'Buy';

    /** The name of the page's forms, for a refusal shown at the top. */
    public const string FORM = 'buyItem';

    /** The query's field, and the form's, that carries an amount the giver chose, in minor units. */
    public const string AMOUNT = 'amount';

    /** The form's field that carries back the total the page drew from the preview ({@see AmountShown}). */
    public const string SHOWN = 'shownTotal';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is buying it.
     * @param  PortalResponses  $responses  The page when the API refuses the item or who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  CheckoutStarts  $starts  The ways to pay Save a card offers.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with an amount the giver chose and what the last sending of the form left.
     * @param  string  $itemId  The item's id, from the path.
     * @param  string  $itemPriceId  The price's id, from the path.
     *
     * @throws NotFoundHttpException For a price the item is not offered at now, or one whose amount the
     *                               giver chooses and the query gives none.
     */
    public function __invoke(Request $request, string $itemId, string $itemPriceId): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $item = $this->pool->readItem($itemId)->answer();
        if ($item instanceof Refusal) {
            return $this->responses->refusedPage($item, 'readItem', self::TITLE);
        }
        $price = self::offeredPrice($item->prices, $itemPriceId);
        $chosen = $price?->price === null ? self::chosenAmount(FormInput::query($request, self::AMOUNT)) : null;
        if (! $price instanceof ItemPrice || ($price->price === null && $chosen === null)) {
            throw new NotFoundHttpException;
        }
        $preview = $this->api->previewItemTake($token->person->id, new PreviewItemTakeRequest($itemPriceId, $chosen ?? Omitted::Field));
        $methods = $this->pool->listPersonPaymentMethods($token->person->id)->answer();
        $amount = $price->price ?? ($preview instanceof Refusal ? null : new Money((int) $chosen, $preview->total->currency));
        // Save a card is drawn where the press charges a card and none is saved: only then are its ways to pay read.
        $savesCard = ! $preview instanceof Refusal && ! ($preview->freeUnits !== null && $preview->freeUnits <= 0) && $preview->charges && $preview->amountDue->amount > 0
            && ! $methods instanceof Refusal && $methods->items === [];

        return new Response($this->views->make('portal.store.buy', [
            'item' => $item,
            'price' => $price,
            'priceWords' => StoreWords::price($price->term, $amount),
            'route' => ['itemId' => $item->id, 'itemPriceId' => $price->id] + ($chosen === null ? [] : [self::AMOUNT => $chosen]),
            'chosen' => $chosen,
            'preview' => $preview instanceof Refusal ? null : $preview,
            'shown' => $preview instanceof Refusal ? null : AmountShown::field($preview->amountDue),
            'previewRefused' => $preview instanceof Refusal ? $this->refusals->forPerson($preview, 'previewItemTake') : null,
            'method' => $methods instanceof Refusal ? null : ($methods->items[0] ?? null),
            'methodsRefused' => $methods instanceof Refusal ? $this->refusals->forPerson($methods, 'listPersonPaymentMethods') : null,
            'faults' => FormFaults::fromSession($this->session),
            'buyKey' => $this->keys->forForm($request, self::FORM),
            'saveChoice' => $savesCard ? $this->starts->offered($this->api)->choice(PaymentPluginUse::RecurringCharges, true) : PaymentChoice::none(),
        ])->render());
    }

    /**
     * An amount the giver chose, in minor units, as the query or the form carries it: digits, above nothing.
     *
     * @param  ?string  $given  What the query or the form gave; null for nothing.
     * @return ?int Null where none is given, or what is given is not such an amount.
     */
    public static function chosenAmount(?string $given): ?int
    {
        if ($given === null || preg_match('/^[1-9]\d{0,11}$/', $given) !== 1) {
            return null;
        }

        return (int) $given;
    }

    /**
     * The price of the item with this id that is offered now.
     *
     * @param  list<ItemPrice>  $prices  The item's prices.
     * @param  string  $itemPriceId  The price's id.
     */
    private static function offeredPrice(array $prices, string $itemPriceId): ?ItemPrice
    {
        foreach ($prices as $price) {
            if ($price->id === $itemPriceId && $price->offered) {
                return $price;
            }
        }

        return null;
    }
}
