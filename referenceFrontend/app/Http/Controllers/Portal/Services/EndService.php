<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\MembershipWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/services/holdings/{serviceHoldingId}/ending`: end one of the member's services
 * (docs/design.md SVC-8, POR-6, `endServiceHolding`): it is charged no more and runs to the end of what is
 * paid, with nothing given back, and its unit stays theirs until an admin finds it empty. A holding asked
 * to end already is answered as it is, so the same press made twice is one. Back to the Services page,
 * with the day it runs until, or the API's refusal at the top. Another person's holding is answered by
 * the API as one that does not exist.
 */
final readonly class EndService
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The Services page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, which carries nothing but its token.
     * @param  string  $serviceHoldingId  The holding's id, from the path.
     */
    public function __invoke(Request $request, string $serviceHoldingId): RedirectResponse
    {
        $page = $this->urls->route('portal.services', [], false);
        $ended = $this->api->endServiceHolding($serviceHoldingId);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endServiceHolding', ShowServices::FORM, $page, ['serviceHoldingId' => $serviceHoldingId]);
        }

        return $this->outcome->done($request, $page, $ended->paidThrough === null
            ? $ended->serviceName.' is ended. You will not be charged for it again.'
            : $ended->serviceName.' is ended. It is yours until '.MembershipWords::day($ended->paidThrough).', and you will not be charged for it again.');
    }
}
