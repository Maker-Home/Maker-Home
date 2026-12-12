<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/webhooks/{webhookSubscriptionId}`: Remove the webhook, in More on the subscription's page,
 * after its confirm (docs/design.md INT-8), by `removeWebhookSubscription`, with the version tag the box was
 * drawn with: nothing more is delivered to its address. Done, the browser goes to where the page was opened
 * from, where that is a page of the admin screens ({@see OpenedFrom::afterGone()}), and to the list otherwise;
 * refused, back to the subscription's page with the API's words, keeping where it was opened from.
 */
final readonly class RemoveWebhookSubscription
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenResponses  $responses  Settles the call.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     * @param  string  $webhookSubscriptionId  The subscription's id.
     */
    public function __invoke(Request $request, string $webhookSubscriptionId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.webhooks.show', ['webhookSubscriptionId' => $webhookSubscriptionId, ...OpenedFrom::kept($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->responses->untagged('removeWebhookSubscription', $backTo, [RecordTags::FIELD => '']);
        }
        $answer = $this->api->removeWebhookSubscription($webhookSubscriptionId, $etag);
        $page = $answer === true
            ? $this->urls->to(OpenedFrom::afterGone($request, $this->urls->route(WebhookSubscriptionList::ROUTE, [], false)))
            : $backTo;

        return $this->responses->settle($answer, 'removeWebhookSubscription', $page, 'Webhook deleted', null, [RecordTags::FIELD => $etag]);
    }
}
