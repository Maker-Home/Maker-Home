<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Replay a delivery: the same hook, with the same id, is put on the job queue for the same address (INT-8,
 * ADM-5).
 *
 * It acts in place, and keeps the page the delivery's page was opened from.
 */
final readonly class ReplayWebhookDelivery
{
    /** The form's name on its page. Its idempotency key makes a second press replay the delivery once (API-4). */
    public const string FORM = 'replay';

    /**
     * @param  IntegrationScreenResponses  $responses  Settles the call.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private IntegrationScreenResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Replay it.
     *
     * @param  Request  $request  The form, with the idempotency key its page drew.
     * @param  string  $webhookDeliveryId  The delivery's id.
     */
    public function __invoke(Request $request, string $webhookDeliveryId): RedirectResponse
    {
        $key = FormInput::filled($request, IdempotencyKeys::FIELD);

        return $this->responses->settle(
            $this->api->replayWebhookDelivery($webhookDeliveryId, $key),
            'replayWebhookDelivery',
            $this->urls->route('admin.webhookDeliveries.show', ['webhookDeliveryId' => $webhookDeliveryId, ...OpenedFrom::kept($request)]),
            'Resend ordered',
            null,
            $key === null ? [] : [IdempotencyKeys::FIELD => $key],
            self::FORM,
        );
    }
}
