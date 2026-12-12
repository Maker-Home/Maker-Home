<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/clients/{clientId}`: remove a client, which can then no longer send people to the
 * sign-in pages, exchange a code or renew a token (`removeClient`, docs/design.md API-14, D185). It asks
 * for a reauthentication each time, and goes with the client's version tag the box was drawn with
 * ({@see RecordTags}). A refusal goes back to the app's page, keeping where it was opened from; once removed,
 * the browser goes to where the page was opened from, where that is a page of the admin screens
 * ({@see OpenedFrom::afterGone()}), and to the list of apps otherwise.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class RemoveClient
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  On to the clients, or back to the client.
     * @param  UrlGenerator  $urls  The app's page and the list of apps.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove the client.
     *
     * @param  Request  $request  The form.
     * @param  string  $clientId  The client's id.
     */
    public function __invoke(Request $request, string $clientId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.clients.show', ['clientId' => $clientId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('removeClient', $request, $backTo);
        }
        $removed = $this->api->removeClient($clientId, $etag);
        if ($removed instanceof Refusal) {
            return $this->responses->actionRefused($removed, 'removeClient', ['clientId' => $clientId], $request, $backTo);
        }

        return $this->responses->to($this->urls->to(OpenedFrom::afterGone($request, $this->urls->route(AppList::ROUTE, [], false))));
    }
}
