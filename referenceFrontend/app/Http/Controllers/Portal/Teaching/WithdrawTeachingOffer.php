<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/teaching/offers/{teachingOfferId}`: Withdraw, on an open offer of the person's under its
 * program in "Programs you teach" (`withdrawTeachingOffer`, docs/design.md EVT-18), behind the kit's
 * "are you sure". The Teaching page comes back and says "Offer withdrawn" once; a refusal is shown at its top, in
 * the server's words.
 */
final readonly class WithdrawTeachingOffer
{
    /** The press's name, as its refusal names it. */
    public const string FORM = 'withdrawTeachingOffer';

    /** The field of a row's Withdraw that names its offer, so that after a refusal only that row carries the tag that was sent. */
    public const string OFFER = 'teachingOfferId';

    /** What the Teaching page says once the offer is withdrawn. */
    public const string WITHDRAWN = 'Offer withdrawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The Teaching page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form.
     * @param  string  $teachingOfferId  The offer.
     */
    public function __invoke(Request $request, string $teachingOfferId): RedirectResponse
    {
        $teaching = $this->urls->route('portal.teaching');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawTeachingOffer', self::FORM, $teaching);
        }
        $withdrawn = $this->api->withdrawTeachingOffer($teachingOfferId, $etag);
        if ($withdrawn instanceof Refusal) {
            return $this->outcome->refused($request, $withdrawn, 'withdrawTeachingOffer', self::FORM, $teaching);
        }

        return $this->outcome->done($request, $teaching, self::WITHDRAWN);
    }
}
