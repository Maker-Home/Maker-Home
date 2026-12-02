<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeTaxClassRequest;
use App\ApiClient\Refusal;
use App\ApiClient\TaxClass;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/taxes/classes`: add a class to the tax table, not taxed (docs/design.md PAY-66,
 * changeTaxClass). Its key is made from its name ({@see TaxForms::keyFor()}), after the classes there are,
 * so a class already kept is never renamed. The API asks a recent reauthentication, so the first answer may
 * draw the dialog that confirms it is you, and its one answer sends the form again. On to the table; a
 * refusal goes back to the form in the API's words.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class AddTaxClass
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  TaxForms  $forms  The table and the class's key.
     * @param  UrlGenerator  $urls  The form and the table.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  MoneyForms  $fields  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private TaxForms $forms,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private MoneyForms $fields,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `name`.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('admin.taxes.classes.create');
        if ($this->access->knownNotPermitted('changeTaxClass')) {
            return $this->outcome->notPermitted($request, ShowAddTaxClass::FORM, $backTo);
        }
        $table = $this->forms->table('Add a tax class');
        if ($table instanceof Response) {
            return $table;
        }
        $name = trim(FormInput::text($request, 'name'));
        $key = TaxForms::keyFor($name, array_map(static fn (TaxClass $class): string => $class->key, $table->classes));
        if ($name === '' || $key === null) {
            return $this->fields->notSent($request, ShowAddTaxClass::FORM, $backTo, ['name' => 'Enter a name that begins with a letter.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeTaxClass', ShowAddTaxClass::FORM, $backTo);
        }
        $added = $this->api->changeTaxClass($key, new ChangeTaxClassRequest($name, false), $etag);
        if ($added instanceof Refusal) {
            return $this->outcome->refused($request, $added, 'changeTaxClass', ShowAddTaxClass::FORM, $backTo, ['taxClassKey' => $key]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.taxes.index'), 'The class '.$added->name.' is added. It is not taxed until it has a rate and you switch it on.');
    }
}
