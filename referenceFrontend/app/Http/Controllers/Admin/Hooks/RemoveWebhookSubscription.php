<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * Removes a subscription, after the page's confirm (docs/design.md INT-8), by
 * `removeWebhookSubscription`: nothing more is delivered to its address. Done, the browser goes to the
 * list; refused, back to the subscription with the API's words.
 */
final readonly class RemoveWebhookSubscription
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  IntegrationScreenAnswers  $answers  Settles the call.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove it.
     *
     * @param  string  $webhookSubscriptionId  The subscription's id.
     */
    public function __invoke(string $webhookSubscriptionId): RedirectResponse
    {
        $answer = $this->api->removeWebhookSubscription($webhookSubscriptionId);
        $page = $answer === true
            ? $this->urls->route('admin.webhooks')
            : $this->urls->route('admin.webhooks.show', ['webhookSubscriptionId' => $webhookSubscriptionId]);

        return $this->answers->settle($answer, 'removeWebhookSubscription', $page, 'The subscription was removed. Nothing more is delivered to its address.');
    }
}
