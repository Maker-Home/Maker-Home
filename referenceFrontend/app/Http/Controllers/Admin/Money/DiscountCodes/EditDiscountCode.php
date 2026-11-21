<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeDiscountCodeRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/discountCodes/{discountCodeId}`: edit a discount code (docs/design.md PAY-17,
 * changeDiscountCode): what it is, its uses in all and for each person, a limit left empty lifted, and its
 * days, the last left empty for no end. A field that cannot be sent sends nothing, and the form says which.
 * On to the code's page; a refusal goes back to the form in the API's words.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class EditDiscountCode
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the code's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $fields  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $fields,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `words` and the limits.
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(Request $request, string $discountCodeId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.discountCodes.edit', ['discountCodeId' => $discountCodeId]);
        $words = trim(FormInput::text($request, 'words'));
        $limits = DiscountCodeLimits::from($request);
        $faults = array_filter([
            'words' => $words === '' ? 'Say what the code is, as an invoice line shows it.' : null,
            'startsOn' => $limits->startsOn === null && ! isset($limits->faults['startsOn']) ? 'Enter the first day it may be used.' : null,
        ]) + $limits->faults;
        if ($faults !== []) {
            return $this->fields->notSent($request, ShowEditDiscountCode::FORM, $backTo, $faults);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeDiscountCode', ShowEditDiscountCode::FORM, $backTo);
        }
        $changed = $this->api->changeDiscountCode($discountCodeId, new ChangeDiscountCodeRequest(
            $words,
            Omitted::Field,
            $limits->usesAllowed,
            $limits->usesPerPerson,
            $limits->startsOn ?? Omitted::Field,
            $limits->endsOn,
        ), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeDiscountCode', ShowEditDiscountCode::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.discountCodes.show', ['discountCodeId' => $discountCodeId]), 'The code '.$changed->code.' is saved.');
    }
}
