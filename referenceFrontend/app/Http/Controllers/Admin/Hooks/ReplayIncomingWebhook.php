<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Replays a stored incoming webhook (docs/design.md OPS-13, INT-9), by `replayIncomingWebhook`: the same
 * job that processes a call is pushed again. Processing the same call twice has no further effect. It acts in
 * place, and keeps where the call's page was opened from.
 */
final readonly class ReplayIncomingWebhook
{
    /** The form's name on its page. Its idempotency key makes a second press replay the stored call once (API-4, R64). */
    public const string FORM = 'replay';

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
     * @param  Request  $request  The form, with the idempotency key its page drew.
     * @param  string  $incomingWebhookId  The stored call's id.
     */
    public function __invoke(Request $request, string $incomingWebhookId): RedirectResponse
    {
        $key = FormInput::filled($request, IdempotencyKeys::FIELD);

        return $this->answers->settle(
            $this->api->replayIncomingWebhook($incomingWebhookId, $key),
            'replayIncomingWebhook',
            $this->urls->route('admin.incomingWebhooks.show', ['incomingWebhookId' => $incomingWebhookId, ...OpenedFrom::kept($request)]),
            'The message will be retried shortly.',
            null,
            $key === null ? [] : [IdempotencyKeys::FIELD => $key],
            self::FORM,
        );
    }
}
