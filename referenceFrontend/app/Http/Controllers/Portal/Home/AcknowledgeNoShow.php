<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Home;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/noShows/{eventRegistrationId}/acknowledgment`: acknowledge the warning for a missed class
 * (docs/design.md EVT-21, acknowledgeNoShow), from the home's card of what is left to finish. Once taken,
 * the warning is gone from the home, which says that it was acknowledged. Acknowledging twice changes nothing, so the
 * form carries no idempotency key. A refusal goes back to the warning's item in the API's own words. It goes
 * with the registration's version tag as the home page read it ({@see RecordTags}).
 */
final readonly class AcknowledgeNoShow
{
    /** What the home says once the warning is acknowledged. */
    public const string DONE = 'You acknowledged the missed class.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The home's address.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Acknowledge it.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventRegistrationId  The registration that is the no-show.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.home');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'acknowledgeNoShow', ShowHome::NO_SHOW_FORM, $backTo);
        }
        $acknowledged = $this->api->acknowledgeNoShow($eventRegistrationId, $etag);
        if ($acknowledged instanceof Refusal) {
            return $this->outcome->refused($request, $acknowledged, 'acknowledgeNoShow', ShowHome::NO_SHOW_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, self::DONE);
    }
}
