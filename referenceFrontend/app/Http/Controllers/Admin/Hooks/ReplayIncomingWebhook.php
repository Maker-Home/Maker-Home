<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * Replays a stored incoming webhook (docs/design.md OPS-13, INT-9), by `replayIncomingWebhook`: the same
 * job that processes a call is pushed again. Processing the same call twice has no further effect.
 */
final readonly class ReplayIncomingWebhook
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
     * Replay it.
     *
     * @param  string  $incomingWebhookId  The stored call's id.
     */
    public function __invoke(string $incomingWebhookId): RedirectResponse
    {
        return $this->answers->settle(
            $this->api->replayIncomingWebhook($incomingWebhookId),
            'replayIncomingWebhook',
            $this->urls->route('admin.incomingWebhooks.show', ['incomingWebhookId' => $incomingWebhookId]),
            'The call was put on the queue to be processed again.',
        );
    }
}
