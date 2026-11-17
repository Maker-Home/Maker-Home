<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetItemTaxClassRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/taxes/items/{itemId}`: set an item's lines apart in a tax class, or put them back
 * in the class of extra items (docs/design.md PAY-67, PAY-72, setItemTaxClass), with on whose advice.
 * It asks a recent reauthentication, so the first answer may draw the dialog that confirms it is you, and
 * its one answer sends the form again. On to the table; a refusal goes back to the form in the API's words.
 */
final readonly class SetItemClass
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the table.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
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
        $set = $this->api->setItemTaxClass($itemId, new SetItemTaxClassRequest(FormInput::filled($request, 'taxClassKey'), TaxForms::advice($request) ?? Omitted::Field));
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setItemTaxClass', ShowSetItemClass::FORM, $backTo, ['itemId' => $itemId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.taxes.index'), $set->taxClassKey === null ? 'The service\'s lines are taxed as extra services are.' : 'The service\'s lines are set apart in their own class.');
    }
}
