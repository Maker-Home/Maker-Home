<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeDiscountCodeRequest;
use App\ApiClient\DiscountCodeWithClaims;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/discountCodes/{discountCodeId}`: the Save of a discount code's page, which is its form
 * (docs/design.md PAY-17, D317, changeDiscountCode): what it is, its uses in all and for each person, a
 * limit left empty lifted, and its days, the last left empty for no end. A field that cannot be sent sends
 * nothing, and the form says which. The code is read first, and only the fields typed otherwise than it
 * stands are sent, in one call, with the version tag the form was drawn with ({@see RecordTags}), so a
 * change made since is refused in the server's words; where none differs, nothing is sent, and a form drawn
 * from a version since changed is answered as the server answers a change made since, with what was typed.
 * A person who may not change codes is refused before anything is read. Back on the code's page with the
 * list it was opened from; a refusal comes back with the refusal at its field, what was typed and the tag
 * it was sent with.
 */
final readonly class ChangeDiscountCode
{
    /** What a person reads where nothing is to be sent and the code changed since the page was drawn, in the server's words for `changedSinceRead`. */
    public const string CHANGED_SINCE = 'Someone changed this since you opened it. Open it again and make your change there.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The code's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  MoneyForms  $fields  A field that cannot be sent.
     * @param  AdminAnswers  $pages  Whether the person may change codes.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private MoneyForms $fields,
        private AdminAnswers $pages,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `words`, the limits and the tag it holds.
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(Request $request, string $discountCodeId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.discountCodes.show', ['discountCodeId' => $discountCodeId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('changeDiscountCode')) {
            return $this->outcome->notPermitted($request, ShowDiscountCode::FORM, $backTo);
        }
        $refused = $this->pages->unlessRoleRefusal('changeDiscountCode');
        if ($refused !== null) {
            return $this->outcome->refusedShown($request, $refused, ShowDiscountCode::FORM, $backTo);
        }
        $words = trim(FormInput::text($request, 'words'));
        $limits = DiscountCodeLimits::from($request);
        $faults = array_filter([
            'words' => $words === '' ? 'Say what the code is, as an invoice line shows it.' : null,
            'startsOn' => $limits->startsOn === null && ! isset($limits->faults['startsOn']) ? 'Enter the first day it may be used.' : null,
        ]) + $limits->faults;
        if ($faults !== []) {
            return $this->fields->notSent($request, ShowDiscountCode::FORM, $backTo, $faults);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeDiscountCode', ShowDiscountCode::FORM, $backTo);
        }
        $code = $this->api->readDiscountCode($discountCodeId);
        if ($code instanceof Refusal) {
            return $this->outcome->refused($request, $code, 'readDiscountCode', ShowDiscountCode::FORM, $backTo);
        }
        $change = self::changeOf($request, $code, $words, $limits);
        if ($change === null) {
            // A field may have been changed by another person since the page was drawn: what was typed is not dropped as no change.
            return $etag === $code->etag ? $this->outcome->done($request, $backTo, 'Nothing was changed.')
                : $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::ChangedSinceRead->value, self::CHANGED_SINCE), ShowDiscountCode::FORM, $backTo);
        }
        $changed = $this->api->changeDiscountCode($discountCodeId, $change, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeDiscountCode', ShowDiscountCode::FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, 'The code '.$changed->code.' is saved.');
    }

    /**
     * The change as changeDiscountCode takes it: each field the form sent and typed otherwise than the code
     * stands, and no other. A field the form did not send is never read as empty, so a limit is not lifted
     * for a field left out of what was posted.
     *
     * @param  Request  $request  The form, to tell which fields it sent.
     * @param  DiscountCodeWithClaims  $code  The code as it stands.
     * @param  string  $words  What it is, as typed.
     * @param  DiscountCodeLimits  $limits  Its limits and days, as typed.
     * @return ?ChangeDiscountCodeRequest Null where nothing differs.
     */
    private static function changeOf(Request $request, DiscountCodeWithClaims $code, string $words, DiscountCodeLimits $limits): ?ChangeDiscountCodeRequest
    {
        $sentWords = $request->exists('words') && $words !== $code->words ? $words : Omitted::Field;
        $usesAllowed = $request->exists('usesAllowed') && $limits->usesAllowed !== $code->usesAllowed ? $limits->usesAllowed : Omitted::Field;
        $usesPerPerson = $request->exists('usesPerPerson') && $limits->usesPerPerson !== $code->usesPerPerson ? $limits->usesPerPerson : Omitted::Field;
        $startsOn = $limits->startsOn !== null && $limits->startsOn !== $code->startsOn ? $limits->startsOn : Omitted::Field;
        $endsOn = $request->exists('endsOn') && $limits->endsOn !== $code->endsOn ? $limits->endsOn : Omitted::Field;
        // The tick is sent with the select, and a tick left off is sent as nothing.
        $affiliationTypeId = $request->exists('affiliationTypeId') && EligibleAffiliationInput::affiliationTypeId($request) !== $code->affiliationType?->id ? EligibleAffiliationInput::affiliationTypeId($request) : Omitted::Field;
        $byItself = $request->exists('affiliationTypeId') && EligibleAffiliationInput::byItself($request) !== $code->appliesByItself ? EligibleAffiliationInput::byItself($request) : Omitted::Field;
        if ([$sentWords, $usesAllowed, $usesPerPerson, $startsOn, $endsOn, $affiliationTypeId, $byItself] === [Omitted::Field, Omitted::Field, Omitted::Field, Omitted::Field, Omitted::Field, Omitted::Field, Omitted::Field]) {
            return null;
        }

        return new ChangeDiscountCodeRequest(words: $sentWords, usesAllowed: $usesAllowed, usesPerPerson: $usesPerPerson, startsOn: $startsOn, endsOn: $endsOn, affiliationTypeId: $affiliationTypeId, appliesByItself: $byItself);
    }
}
