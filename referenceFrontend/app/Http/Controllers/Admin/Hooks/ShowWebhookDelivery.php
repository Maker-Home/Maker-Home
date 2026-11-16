<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\WebhookDelivery;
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
 * One delivery to an outgoing webhook (docs/design.md INT-8, ADM-5), by `readWebhookDelivery`, with what
 * was sent: the hook's ids, the fields that changed and, on a subscription that carries personal data,
 * its facts. A replay is offered to a person the API says may replay. The operation asks for a recent
 * reauthentication, as the log does.
 */
final readonly class ShowWebhookDelivery
{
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
     * @param  string  $webhookDeliveryId  The delivery's id.
     */
    public function __invoke(Request $request, string $webhookDeliveryId): View|Response|RedirectResponse
    {
        $delivery = $this->api->readWebhookDelivery($webhookDeliveryId);
        if (! $delivery instanceof WebhookDelivery) {
            return $this->answers->unreadable($delivery, 'readWebhookDelivery', 'Webhook delivery', new ReauthenticationFor(['webhookDeliveryId' => $webhookDeliveryId], $request));
        }

        return $this->views->make('admin.hooks.delivery', [
            'delivery' => $delivery,
            'mayReplay' => $this->permissions->holds(PermissionKey::SystemWebhookDeliveryReplay),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
