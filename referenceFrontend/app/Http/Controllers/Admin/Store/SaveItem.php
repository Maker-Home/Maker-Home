<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Item;
use App\ApiClient\Omitted;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SetItemTaxClassRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/store` and `PATCH /admin/store/{itemId}`: add an item or edit one (docs/design.md SVC-1,
 * SVC-3, POR-20, PAY-18, createItem, changeItem), from its form ({@see ItemInput}), with every amount in
 * the organization's currency, and go to the item's page; an item edited from the Store's list goes back to
 * that list as the person had it ({@see RefererPage}), which the modal then redraws in place. Where the form drew the tax class and the class
 * chosen is not the item's, it is set after (setItemTaxClass), with on whose advice, from the item as the save
 * answered it and its version tag, so nothing is read again for it. A refusal goes back to
 * the form in the API's words, with what was typed put back; a refused tax class goes back to the form of
 * the item as it now stands, which a new one then is. A press of "+ Add price" or a row's Remove sent with
 * script off saves nothing and draws the form again with one row more or one row less
 * ({@see FormOutcome::rowsChanged()}).
 */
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
     * @param  UrlGenerator  $urls  The item's page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form ({@see ItemInput}), and an edit's tag it was drawn with.
     * @param  ?string  $itemId  The item edited, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $itemId = null): RedirectResponse
    {
        $backTo = $itemId === null ? $this->urls->route('admin.store.new') : $this->urls->route('admin.store.edit', ['itemId' => $itemId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $operation = $itemId === null ? 'createItem' : 'changeItem';
        $currency = $this->organization->organization()?->currency;
        if ($currency === null) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::Unavailable->value,
                'Nothing was saved: the organization\'s currency could not be read. Try again in a minute.', 'readOrganization was refused or did not answer.', [], null, null, null, null, null, null, null, null, null, null, null, null)),
                $operation, self::FORM, $backTo);
        }
        $input = new ItemInput($request, $currency);
        if ($itemId === null) {
            $body = $input->toCreate();
            if ($body instanceof Refusal) {
                return $this->outcome->refused($request, $body, $operation, self::FORM, $backTo);
            }
            $saved = $this->api->createItem($body);
        } else {
            $etag = RecordTags::sent($request);
            if ($etag === null) {
                return $this->outcome->untagged($request, $operation, self::FORM, $backTo);
            }
            $body = $input->toChange();
            if ($body instanceof Refusal) {
                return $this->outcome->refused($request, $body, $operation, self::FORM, $backTo);
            }
            $saved = $this->api->changeItem($itemId, $body, $etag);
        }
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, $operation, self::FORM, $backTo);
        }
        $taxClass = $this->taxClassToSet($request, $saved);
        $classed = $taxClass === null ? null : $this->api->setItemTaxClass($saved->id, $taxClass, $saved->etag);
        if ($classed instanceof Refusal) {
            return $this->outcome->refused($request, $classed, 'setItemTaxClass', self::FORM, $this->urls->route('admin.store.edit', ['itemId' => $saved->id]),
                $itemId === null ? null : ['itemId' => $saved->id]);
        }

        $page = $itemId === null ? null : RefererPage::at($request, $this->urls->route('admin.store.index'));

        return $this->outcome->done($request, $page ?? $this->urls->route('admin.store.show', ['itemId' => $saved->id]), $itemId === null
            ? $saved->name.' was added.'.($saved->numbered ? ' Add its units next.' : '')
            : $saved->name.' was saved.');
    }

    /**
     * The tax class to set where the form drew it and the class chosen is not the item's; null where nothing
     * is to be set.
     *
     * @param  Request  $request  The form.
     * @param  Item  $item  The item as it was saved.
     */
    private function taxClassToSet(Request $request, Item $item): ?SetItemTaxClassRequest
    {
        if ($item->donation || ! $request->has(self::TAX_CLASS) || ! $this->access->holds(PermissionKey::MoneyTaxTableManage)) {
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
