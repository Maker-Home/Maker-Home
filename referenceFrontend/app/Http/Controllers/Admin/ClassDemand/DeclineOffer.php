<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\DeclineTeachingOfferRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/classDemand/offers/{teachingOfferId}/decline`: Decline, from the confirm box of a row of
 * the Offers tab (`declineTeachingOffer`, docs/design.md EVT-18), with the reason the instructor is told
 * and the key the row drew. The tab then says "Offer declined" once; a refusal is shown at its top in
 * the server's words.
 */
final readonly class DeclineOffer
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The tab.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The name of a row's form, as its refusal names it.
     *
     * @param  string  $teachingOfferId  The offer.
     */
    public static function form(string $teachingOfferId): string
    {
        return 'declineOffer-'.$teachingOfferId;
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $teachingOfferId  The offer.
     */
    public function __invoke(Request $request, string $teachingOfferId): RedirectResponse
    {
        $backTo = ClassDemandTabs::asPressedOn($request, $this->urls->route('admin.classDemand.offers'));
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'declineTeachingOffer', self::form($teachingOfferId), $backTo);
        }
        $reason = FormInput::text($request, 'reason');
        $declined = $reason === ''
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Give the reason.', 'The frontend did not send the form: the reason is empty.', ['reason' => 'Give the reason.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->declineTeachingOffer($teachingOfferId, new DeclineTeachingOfferRequest($reason), $etag, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($declined instanceof Refusal) {
            return $this->outcome->refused($request, $declined, 'declineTeachingOffer', self::form($teachingOfferId), $backTo);
        }

        return $this->outcome->shown($request, $backTo, 'offersList');
    }
}
