<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\IncomingWebhook;
use App\ApiClient\PermissionKey;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\ProofFor;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One stored incoming webhook (docs/design.md OPS-13, INT-9), by `readIncomingWebhook`, with the message
 * as it arrived, shown as plain text: it was written by an outside system, and can hold a payer's
 * address or a reference to a payment method. A replay is offered to a person the API says may replay,
 * and to the same person, on a call that failed, the way to give it up ({@see RefuseIncomingWebhook}).
 * The operation asks for a recent fresh proof.
 */
final readonly class ShowIncomingWebhook
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page, or the fresh proof.
     * @param  AdminFeedback  $feedback  What the last replay said.
     * @param  CurrentPerson  $permissions  Whether to offer a replay.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private CurrentPerson $permissions,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $incomingWebhookId  The stored call's id.
     */
    public function __invoke(Request $request, string $incomingWebhookId): View|Response|RedirectResponse
    {
        $call = $this->api->readIncomingWebhook($incomingWebhookId);
        if (! $call instanceof IncomingWebhook) {
            return $this->answers->unreadable($call, 'readIncomingWebhook', 'Incoming webhook', new ProofFor(['incomingWebhookId' => $incomingWebhookId], $request));
        }

        return $this->views->make('admin.hooks.incomingOne', [
            'call' => $call,
            'mayReplay' => $this->permissions->holds(PermissionKey::SystemIncomingWebhookReplay),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
