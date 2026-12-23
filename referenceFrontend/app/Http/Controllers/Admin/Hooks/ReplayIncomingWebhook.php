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
 * Replay a stored incoming webhook: the same job that processes a call is pushed again (OPS-13, INT-9).
 *
 * Processing the same call twice has no further effect. It acts in place, and keeps the page the call's
 * page was opened from.
 */
final readonly class ReplayIncomingWebhook
{
    /** The form's name on its page. Its idempotency key makes a second press replay the stored call once (API-4). */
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
     * @param  string  $incomingWebhookId  The stored call's id.
     */
    public function __invoke(Request $request, string $incomingWebhookId): RedirectResponse
    {
        $key = FormInput::filled($request, IdempotencyKeys::FIELD);

        return $this->responses->settle(
            $this->api->replayIncomingWebhook($incomingWebhookId, $key),
            'replayIncomingWebhook',
            $this->urls->route('admin.incomingWebhooks.show', ['incomingWebhookId' => $incomingWebhookId, ...OpenedFrom::kept($request)]),
            'Retry ordered',
            null,
            $key === null ? [] : [IdempotencyKeys::FIELD => $key],
            self::FORM,
        );
    }
}
