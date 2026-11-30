<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\TakeItemRequest;
use App\Enums\PageReason;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\ItemWords;
use App\Support\Payments\AmountShown;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/store/{itemId}/prices/{itemPriceId}/purchases`: buy the item, or give to the donation,
 * at that price (docs/design.md POR-20, PAY-18, SVC-2, W-20, `takeItem`), with the amount the giver
 * chose where the price has none. A recurring price starts a recurring item, with a free unit held at
 * once for a numbered one; a price paid once holds nothing. What is charged goes to the saved card and is
 * carried out by a worker, so the browser goes on to the charge's page, which waits for it; one that
 * charges nothing goes back to the Store, which says so. The form's key is sent once, so a second press
 * buys it once. A refusal, such as no unit free or no saved card, goes back to the page the press was
 * made on, in the API's words. The press sends the total the page drew from the preview as `expectedTotal`
 * ({@see AmountShown}), and works nothing out: where the server refuses it as `priceChanged`, the page
 * is drawn again from a fresh preview, with the server's words at the top.
 */
#[AnswersWith(PageReason::Payment)]
final readonly class BuyItem
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is buying it.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Buy it.
     *
     * @param  Request  $request  The form, with its idempotency key and an amount the giver chose.
     * @param  string  $itemId  The item's id, from the path.
     * @param  string  $itemPriceId  The price's id, from the path.
     */
    public function __invoke(Request $request, string $itemId, string $itemPriceId): RedirectResponse
    {
        $chosen = ShowBuyItem::chosenAmount(FormInput::filled($request, ShowBuyItem::AMOUNT));
        $backTo = $this->urls->route('portal.store.buy', ['itemId' => $itemId, 'itemPriceId' => $itemPriceId] + ($chosen === null ? [] : [ShowBuyItem::AMOUNT => $chosen]), false);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowBuyItem::FORM, $backTo);
        }
        // The total the page drew from the preview, sent as it is: the server charges it or refuses. A form
        // that carries none is drawn again from a fresh preview, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, ShowBuyItem::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($backTo, 303);
        }
        $bought = $this->api->takeItem($token->person->id, new TakeItemRequest($itemPriceId, $shown, $chosen ?? Omitted::Field), PaymentForms::keyOf($request, $this->keys));
        if ($bought instanceof Refusal) {
            return $this->outcome->refused($request, $bought, 'takeItem', ShowBuyItem::FORM, $backTo, ['personId' => $token->person->id]);
        }
        if ($bought->charge !== null) {
            return new RedirectResponse($this->urls->route('portal.store.charge', ['chargeId' => $bought->charge->id], false), 303);
        }
        $store = $this->urls->route('portal.store', [], false);
        $recurring = $bought->recurringItem;
        if ($recurring === null) {
            return $this->outcome->done($request, $store, 'Thank you.');
        }

        return $this->outcome->done($request, $store, 'You now have '.$recurring->item->name.'.'
            .($recurring->unit !== null ? ' Yours is '.ItemWords::unit($recurring->unit).'.' : ''));
    }
}
