<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\IncomingWebhook;
use App\ApiClient\PermissionKey;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One stored incoming webhook (docs/design.md OPS-13, INT-9), by `readIncomingWebhook`, with what was kept
 * of the message, shown as plain text: it was written by an outside system, and can hold a payer's
 * address or a reference to a payment method. Where nothing of it is kept, the page says why: the call
 * was refused, what was kept was cleared, or it cannot be read now. A replay is offered to a person the
 * API says may replay, where something of the call is kept, and to the same person, where the API says
 * the call can be given up now, the way to give it up ({@see RefuseIncomingWebhook}). The operation asks
 * for a recent reauthentication.
 *
 * Retry and Give it up act in place (public/assets/parts.js): each redraws the head, with the state and
 * what may still be pressed, how its processing stands and the message ({@see self::PARTS}).
 */
final readonly class ShowIncomingWebhook
{
    /** The parts Retry and Give it up redraw: the head, with the state and its actions, the processing and the message, which giving it up may delete. */
    public const string PARTS = 'incomingHead incomingProcessing incomingMessage';

    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page, or the reauthentication.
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
            return $this->answers->unreadable($call, 'readIncomingWebhook', 'Incoming webhook', new ReauthenticationFor(['incomingWebhookId' => $incomingWebhookId], $request));
        }

        return $this->views->make('admin.hooks.incomingOne', [
            'call' => $call,
            'mayReplay' => $this->permissions->holds(PermissionKey::SystemIncomingWebhookReplay),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
