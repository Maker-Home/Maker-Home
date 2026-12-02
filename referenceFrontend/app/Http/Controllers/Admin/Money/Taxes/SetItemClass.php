<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetItemTaxClassRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/taxes/items/{itemId}`: set an item's lines apart in a tax class, or put them back
 * in the class of extra items (docs/design.md PAY-67, PAY-72, setItemTaxClass), with on whose advice.
 * It asks a recent reauthentication, so the first answer may draw the dialog that confirms it is you, and
 * its one answer sends the form again. On to the table; a refusal goes back to the form in the API's words.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SetItemClass
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the table.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `taxClassKey`, empty for the class of extra items, and `advisedBy`.
     * @param  string  $itemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $itemId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.taxes.items.edit', ['itemId' => $itemId]);
        if ($this->access->knownNotPermitted('setItemTaxClass')) {
            return $this->outcome->notPermitted($request, ShowSetItemClass::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setItemTaxClass', ShowSetItemClass::FORM, $backTo);
        }
        // The answer is the item, which leaves its class out to a caller who may not manage items, so the
        // sentence says what was set.
        $key = FormInput::filled($request, 'taxClassKey');
        $set = $this->api->setItemTaxClass($itemId, new SetItemTaxClassRequest($key, TaxForms::advice($request) ?? Omitted::Field), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setItemTaxClass', ShowSetItemClass::FORM, $backTo, ['itemId' => $itemId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.taxes.index'), $key === null ? 'The item\'s lines are taxed as extra services are.' : 'The item\'s lines are set apart in their own class.');
    }
}
