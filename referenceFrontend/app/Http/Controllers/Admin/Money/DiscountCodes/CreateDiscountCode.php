<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateDiscountCodeRequest;
use App\ApiClient\CreateDiscountCodeRequestLineType;
use App\ApiClient\MoneyInput;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\BillingWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/discount-codes`: create a discount code (PAY-17, createDiscountCode). What it
 * takes off is an amount, typed in whole units of the currency, or a share, typed as a percentage; a field
 * that cannot be sent sends nothing, and the form says which. It may be limited to an affiliation
 * type, and apply to it by itself (MEM-23). The Create of the new code's page
 * ({@see ShowCreateDiscountCode}), sent as a page: on to the code's page; a refusal, a code taken already
 * among them, goes back to the new code's page in the API's words, with what was typed. It goes with the
 * idempotency key the form carries, so a second press makes one code (API-4).
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateDiscountCode
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the code's page.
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
     * @param  Request  $request  The form, with `code`, `words`, `lineType`, `off`, `amountOff` or `shareOff`, the limits, the currency and the idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.discountCodes.create');
        if ($this->access->knownNotPermitted('createDiscountCode')) {
            return $this->outcome->notPermitted($request, ShowCreateDiscountCode::FORM, $backTo);
        }
        $currency = MoneyForms::currency($request);
        $code = trim(FormInput::text($request, 'code'));
        $words = trim(FormInput::text($request, 'words'));
        $typedType = FormInput::text($request, 'lineType');
        $lineType = $typedType === '' ? null : CreateDiscountCodeRequestLineType::tryFrom($typedType);
        $byShare = FormInput::text($request, 'off') === 'share';
        $amount = $byShare ? null : MoneyForms::amount($request, 'amountOff', $currency);
        $share = $byShare ? BillingWords::millionths(FormInput::text($request, 'shareOff')) : null;
        $limits = DiscountCodeLimits::from($request);
        $faults = array_filter([
            'code' => preg_match('/^[A-Za-z0-9-]{6,40}$/', $code) === 1 ? null : 'Enter six to forty letters, digits and dashes.',
            'words' => $words === '' ? 'Say what the code is, as an invoice line shows it.' : null,
            'lineType' => $typedType !== '' && $lineType === null ? 'Choose a type of line.' : null,
            'amountOff' => ! $byShare && $amount === null ? MoneyForms::amountFault($currency) : null,
            'shareOffMillionths' => $byShare && ($share === null || $share === 0) ? 'Enter a percentage above 0 and at most 100.' : null,
        ]) + $limits->faults;
        if ($faults !== []) {
            return $this->fields->notSent($request, ShowCreateDiscountCode::FORM, $backTo, $faults);
        }
        $created = $this->api->createDiscountCode(new CreateDiscountCodeRequest(
            $code,
            $words,
            $lineType,
            $amount !== null ? new MoneyInput($amount, $currency) : Omitted::Field,
            $share ?? Omitted::Field,
            Omitted::Field,
            $limits->usesAllowed,
            $limits->usesPerPerson,
            $limits->startsOn ?? Omitted::Field,
            $limits->endsOn,
            EligibleAffiliationInput::affiliationTypeId($request) ?? Omitted::Field,
            EligibleAffiliationInput::byItself($request) ? true : Omitted::Field,
        ), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($created instanceof Refusal) {
            return $this->outcome->refused($request, $created, 'createDiscountCode', ShowCreateDiscountCode::FORM, $backTo);
        }

        return $this->outcome->to($this->urls->route('admin.discountCodes.show', ['discountCodeId' => $created->id]));
    }
}
