<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeTaxClassRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/taxes/classes/{taxClassKey}`: edit a tax class (docs/design.md PAY-66, PAY-72,
 * changeTaxClass): its name, whether it is taxed, and on whose advice. A name left empty sends nothing. The
 * API refuses a class switched to taxed with no rate, and one taxed with nobody's advice, in its own words.
 * It asks a recent reauthentication, so the first answer may draw the dialog that confirms it is you, and
 * its one answer sends the form again. On to the table; a refusal goes back to the form.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class EditTaxClass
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
     * @param  Request  $request  The form, with `name`, `taxed` and `advisedBy`.
     * @param  string  $taxClassKey  The class's key, from the path.
     */
    public function __invoke(Request $request, string $taxClassKey): RedirectResponse
    {
        $backTo = $this->urls->route('admin.taxes.classes.edit', ['taxClassKey' => $taxClassKey]);
        if ($this->access->knownNotPermitted('changeTaxClass')) {
            return $this->outcome->notPermitted($request, ShowEditTaxClass::FORM, $backTo);
        }
        $name = trim(FormInput::text($request, 'name'));
        if ($name === '') {
            return $this->fields->notSent($request, ShowEditTaxClass::FORM, $backTo, ['name' => 'Enter the class\'s name.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeTaxClass', ShowEditTaxClass::FORM, $backTo);
        }
        $changed = $this->api->changeTaxClass($taxClassKey, new ChangeTaxClassRequest($name, FormInput::ticked($request, 'taxed'), TaxForms::advice($request) ?? Omitted::Field), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeTaxClass', ShowEditTaxClass::FORM, $backTo, ['taxClassKey' => $taxClassKey]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.taxes.index'), $changed->taxed ? 'The class '.$changed->name.' is saved, and its lines are taxed.' : 'The class '.$changed->name.' is saved. Its lines are not taxed.');
    }
}
