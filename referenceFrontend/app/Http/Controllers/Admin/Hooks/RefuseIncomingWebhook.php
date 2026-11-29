<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Gives up a stored incoming webhook that failed (docs/design.md OPS-13, INT-9), by `refuseIncomingWebhook`,
 * from the call's page behind a confirm that says what is thrown away: the call is marked refused and is
 * not processed, and the later calls about its record, which it held, go on without it. A proven call
 * given up can still be processed again from its page. Done or refused, the browser goes back to the
 * call's page, keeping where it was opened from, a refusal in the API's words.
 */
final readonly class RefuseIncomingWebhook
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
     * Give it up.
     *
     * @param  Request  $request  The confirm's form, with where the page was opened from in its query.
     * @param  string  $incomingWebhookId  The stored call's id.
     */
    public function __invoke(Request $request, string $incomingWebhookId): RedirectResponse
    {
        return $this->answers->settle(
            $this->api->refuseIncomingWebhook($incomingWebhookId),
            'refuseIncomingWebhook',
            $this->urls->route('admin.incomingWebhooks.show', ['incomingWebhookId' => $incomingWebhookId, ...OpenedFrom::kept($request)]),
            'The message was given up. Later messages about the same record no longer wait for it.',
        );
    }
}
