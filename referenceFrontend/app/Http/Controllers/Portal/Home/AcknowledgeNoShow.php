<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Home;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/noShows/{eventRegistrationId}/acknowledgment`: acknowledge the warning for a missed class
 * (docs/design.md EVT-21, acknowledgeNoShow), from the home's card of what is left to finish. Once taken,
 * the warning is gone from the home, which says nothing more. Acknowledging twice changes nothing, so the
 * form carries no idempotency key. A refusal goes back to the warning's item in the API's own words.
 */
final readonly class AcknowledgeNoShow
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where a refusal goes.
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
        $acknowledged = $this->api->acknowledgeNoShow($eventRegistrationId);
        if ($acknowledged instanceof Refusal) {
            return $this->outcome->refused($request, $acknowledged, 'acknowledgeNoShow', ShowHome::NO_SHOW_FORM, $backTo);
        }

        return new RedirectResponse($backTo, 303);
    }
}
