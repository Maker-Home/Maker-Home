<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Taxes;

use App\ApiClient\ApiClient;
use App\ApiClient\InvoiceLineType;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetLineTypeTaxClassRequest;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyWords;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/taxes/lineTypes/{lineType}`: put a type of invoice line in a tax class, or in none
 * (docs/design.md PAY-66, PAY-72, setLineTypeTaxClass), with on whose advice. It asks a recent
 * reauthentication, so the first answer may draw the dialog that confirms it is you, and its one answer
 * sends the form again. On to the table; a refusal goes back to the form in the API's words.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SetLineTypeClass
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the table.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  AdminAnswers  $pages  The page for a type this frontend does not know.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private AdminAnswers $pages,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `taxClassKey`, empty for none, and `advisedBy`.
     * @param  string  $lineType  The type, from the path.
     */
    public function __invoke(Request $request, string $lineType): RedirectResponse|Response
    {
        $type = InvoiceLineType::tryFrom($lineType);
        if ($type === null) {
            return $this->pages->shownRefusedPage(new ShownRefusal('notFound', 'There is no such type of line.'), 'Tax class');
        }
        $backTo = $this->urls->route('admin.taxes.lineTypes.edit', ['lineType' => $type->value]);
        if ($this->access->knownNotPermitted('setLineTypeTaxClass')) {
            return $this->outcome->notPermitted($request, ShowSetLineTypeClass::FORM, $backTo);
        }
        $key = FormInput::filled($request, 'taxClassKey');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setLineTypeTaxClass', ShowSetLineTypeClass::FORM, $backTo);
        }
        $set = $this->api->setLineTypeTaxClass($type, new SetLineTypeTaxClassRequest($key, TaxForms::advice($request) ?? Omitted::Field), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setLineTypeTaxClass', ShowSetLineTypeClass::FORM, $backTo, ['lineType' => $type->value]);
        }

        $inClass = false;
        foreach ($set->lineTypes as $row) {
            if ($row->lineType === $type) {
                $inClass = $row->taxClassKey !== null;
            }
        }

        return $this->outcome->done($request, $this->urls->route('admin.taxes.index'), MoneyWords::lineType($type).' lines are '.($inClass ? 'taxed as their class is.' : 'in no class, so they are not taxed.'));
    }
}
