<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /portal/store/{itemId}/gift`: the Store's form for a donation whose giver chooses the amount
 * (docs/design.md POR-20, PAY-18): the amount typed in whole units of the organization's currency
 * (`readOrganization`, never chosen), and how often, "One time" or "Monthly" (`term`). It reads the item
 * (`readItem`) for its offered price of that term with no amount set, and goes on to the page that gives
 * it ({@see ShowBuyItem}) with the amount in minor units. An amount that is none, or a term the item does
 * not offer so, goes back to the item's page ({@see ShowStoreItem}) with the reason beside the form; a
 * refusal of the API, in its words, there too, or at the Store where the item could not be read.
 */
final readonly class ShowGiveAmount
{
    /** The form's field that says how often. */
    public const string TERM = 'term';

    /** What the Store says where the amount typed is not one, beside the amount. */
    private const string NOT_SENT = 'Some of what you entered is not right.';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $organization  The currency an amount is typed in.
     * @param  FormOutcome  $outcome  Back with a refusal.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $organization,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Go on to the page that gives it.
     *
     * @param  Request  $request  The form: the amount and how often.
     * @param  string  $itemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $itemId): RedirectResponse
    {
        $this->access->token();
        $store = $this->urls->route('portal.store', [], false);
        $back = $this->urls->route('portal.store.item', ['itemId' => $itemId], false);
        $item = $this->pool->readItem($itemId)->answer();
        if ($item instanceof Refusal) {
            return $this->outcome->refused($request, $item, 'readItem', ShowStore::FORM, $store);
        }
        $currency = $this->organization->organization()?->currency;
        if ($currency === null) {
            return $this->outcome->refused($request, PortalRefusals::unreadable(), 'readOrganization', ShowStore::FORM, $back);
        }
        $term = FormInput::query($request, self::TERM);
        $priceId = null;
        foreach ($item->prices as $price) {
            if ($price->offered && $price->price === null && StoreWords::termValue($price->term) === $term) {
                $priceId = $price->id;
            }
        }
        $typed = FormInput::query($request, ShowBuyItem::AMOUNT);
        $amount = $typed === null ? null : MoneyAmount::minorUnits($typed, $currency);
        if ($amount === null || $amount <= 0 || $priceId === null) {
            $faults = array_filter([
                ShowBuyItem::AMOUNT => $amount === null || $amount <= 0 ? MoneyForms::amountFault($currency) : null,
                self::TERM => $priceId === null ? 'Choose how often.' : null,
            ]);

            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::NOT_SENT,
                'The frontend could not send the gift: an amount it cannot read, or how often the item is not given.', $faults, null, null, null, null, null, null, null, null, null, null, null, null)), 'readItem', ShowStore::FORM, $back);
        }

        return new RedirectResponse($this->urls->route('portal.store.buy', ['itemId' => $item->id, 'itemPriceId' => $priceId, ShowBuyItem::AMOUNT => $amount], false), 303);
    }
}
