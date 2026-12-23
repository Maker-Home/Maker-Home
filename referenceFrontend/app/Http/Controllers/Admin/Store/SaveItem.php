<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Item;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SetItemTaxClassRequest;
use App\Enums\PageReason;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/store`: Create on the new item's page (SVC-1, SVC-3, PAY-67).
 *
 * The item is made with the page's idempotency key, so a second press makes it once, and its tax class is set
 * after, from the item as the creation answered it, since a class needs the item to exist. A class chosen by
 * a person known not to be allowed to set it is answered as its disabled field would be, before anything is
 * sent. A refused tax class goes to the new item's page, which then exists, with the line that the other
 * changes were saved ({@see SeveralCallSave}).
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class SaveItem
{
    /** The form's name on its page. */
    public const string FORM = 'item';

    /** The form's field of the tax class, drawn only where the person may set it. */
    public const string TAX_CLASS = 'taxClassKey';

    /** The form's field of on whose advice the tax class is set. */
    public const string ADVISED_BY = 'advisedBy';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  UrlGenerator  $urls  The item's page and the new item's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refused tax class as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form ({@see ItemInput}) with its idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.store.new');
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        // The tax class is drawn disabled for a person who may not set it: one chosen anyway is answered so, before the item is made.
        if (FormInput::filled($request, self::TAX_CLASS) !== null && $this->access->knownNotPermitted('setItemTaxClass')) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $currency = $this->organization->organization()?->currency;
        if ($currency === null) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::Unavailable->value,
                'Nothing was saved: the organization\'s currency could not be read. Try again in a minute.', 'readOrganization was refused or did not answer.', [], null, null, null, null, null, null, null, null, null, null, null, null)),
                'createItem', self::FORM, $backTo);
        }
        $body = (new ItemInput($request, $currency))->toCreate();
        if ($body instanceof Refusal) {
            return $this->outcome->refused($request, $body, 'createItem', self::FORM, $backTo);
        }
        $saved = $this->api->createItem($body, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, 'createItem', self::FORM, $backTo);
        }
        $page = $this->urls->route('admin.store.show', ['itemId' => $saved->id]);
        $taxClass = $this->taxClassToSet($request, $saved);
        $classed = $taxClass === null ? null : $this->api->setItemTaxClass($saved->id, $taxClass, $saved->etag);
        if ($classed instanceof Refusal) {
            // The item was made, so the refusal is drawn as one after an earlier call saved, on its own page.
            $save = new SeveralCallSave($saved->etag, 2);
            $save->madeOutside($saved->etag);
            $save->madeOutside($classed);

            return $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($classed, 'setItemTaxClass'), self::FORM, $page)
                ?? $this->outcome->refused($request, $classed, 'setItemTaxClass', self::FORM, $page);
        }

        return $this->outcome->to($page);
    }

    /**
     * The tax class to set where the form drew it and a class other than the new item's was chosen; null where
     * nothing is to be set.
     *
     * @param  Item  $item  The item as it was made.
     */
    private function taxClassToSet(Request $request, Item $item): ?SetItemTaxClassRequest
    {
        if ($item->donation || ! $request->has(self::TAX_CLASS) || ! $this->access->mayCall('setItemTaxClass')) {
            return null;
        }
        $chosen = FormInput::filled($request, self::TAX_CLASS);
        if ($chosen === $item->taxClassKey) {
            return null;
        }
        $advisedBy = FormInput::filled($request, self::ADVISED_BY);

        return new SetItemTaxClassRequest($chosen, $advisedBy ?? Omitted::Field);
    }
}
