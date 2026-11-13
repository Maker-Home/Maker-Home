<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * Replays a delivery (docs/design.md INT-8, ADM-5), by `replayWebhookDelivery`: the same hook, with the
 * same id, is put on the job queue for the same address.
 */
final readonly class ReplayWebhookDelivery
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
     * @param  string  $webhookDeliveryId  The delivery's id.
     */
    public function __invoke(string $webhookDeliveryId): RedirectResponse
    {
        return $this->answers->settle(
            $this->api->replayWebhookDelivery($webhookDeliveryId),
            'replayWebhookDelivery',
            $this->urls->route('admin.webhookDeliveries.show', ['webhookDeliveryId' => $webhookDeliveryId]),
            'The delivery was put on the queue again, with the same hook and the same id.',
        );
    }
}
