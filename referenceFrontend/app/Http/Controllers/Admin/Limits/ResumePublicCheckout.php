<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/limits/checkout/pause`: resume public checkout, in one step, whether an admin or the guard
 * paused it (SEC-12, SEC-29).
 *
 * With no pause holding the API changes nothing. The press goes with the version tag of the record the form
 * was drawn from, and a change made since is refused in the server's words.
 */
final readonly class ResumePublicCheckout
{
    /**
     * @param  AdminResponses  $responses  Back to the public checkout page.
     * @param  UrlGenerator  $urls  The public checkout page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Resume it.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.limits.checkout');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('resumePublicCheckout', $request, $backTo);
        }
        $resumed = $this->api->resumePublicCheckout($etag);
        if ($resumed instanceof Refusal) {
            return $this->responses->actionRefused($resumed, 'resumePublicCheckout', [], $request, $backTo);
        }

        return $this->responses->shown($this->urls->route('admin.limits.checkout'), ShowPublicCheckout::PARTS);
    }
}
