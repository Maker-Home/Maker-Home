<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\AddTaxRateRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\BillingWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/taxes/classes/{taxClassKey}/rates`: add a rate to a tax class (PAY-66,
 * addTaxRate): the tax's name, its rate typed as a percentage and sent in millionths, and its first day. A
 * field that cannot be sent sends nothing, and the form says which. It asks a recent reauthentication, so
 * the first answer may draw the dialog that confirms it is you, and its one answer sends the form again.
 * It goes with the idempotency key the form carries, so a second press adds one rate (API-4). On to the
 * table; a refusal goes back to the form in the API's words.
 */
final readonly class AddTaxRate
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the table.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  MoneyForms  $fields  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private MoneyForms $fields,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `name`, `rate`, `startsOn` and the idempotency key.
     * @param  string  $taxClassKey  The class's key, from the path.
     */
    public function __invoke(Request $request, string $taxClassKey): RedirectResponse
    {
        $backTo = $this->urls->route('admin.taxes.rates.create', ['taxClassKey' => $taxClassKey]);
        if ($this->access->knownNotPermitted('addTaxRate')) {
            return $this->outcome->notPermitted($request, ShowAddTaxRate::FORM, $backTo);
        }
        $name = trim(FormInput::text($request, 'name'));
        $rate = BillingWords::millionths(FormInput::text($request, 'rate'));
        $startsOn = MoneyForms::day($request, 'startsOn');
        $faults = array_filter([
            'name' => $name === '' ? 'Enter the tax\'s name, as an invoice shows it.' : null,
            'rateMillionths' => $rate === null ? 'Enter a percentage from 0 to 100, such as 7.5, with at most four decimal places.' : null,
            'startsOn' => $startsOn === null ? 'Enter the first day it is charged.' : null,
        ]);
        if ($name === '' || $rate === null || $startsOn === null) {
            return $this->fields->notSent($request, ShowAddTaxRate::FORM, $backTo, $faults);
        }
        $added = $this->api->addTaxRate($taxClassKey, new AddTaxRateRequest($name, $rate, $startsOn), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'addTaxRate', ShowAddTaxRate::FORM, $backTo, ['taxClassKey' => $taxClassKey]);
        }

        return $this->outcome->shown($request, $this->urls->route('admin.taxes.index'), ShowTaxTable::TABLE);
    }
}
