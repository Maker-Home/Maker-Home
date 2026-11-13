<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\WebhookSubscription;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * One outgoing webhook subscription (docs/design.md INT-8), by `readWebhookSubscription`, with the form
 * that changes it and the confirm that removes it, offered to a person the API says may manage
 * subscriptions, and a link to its deliveries. The signing secret is never shown here: the API shows it
 * once, when it is made.
 */
final readonly class ShowWebhookSubscription
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  CurrentPerson  $permissions  Which forms to offer.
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
     * @param  string  $webhookSubscriptionId  The subscription's id.
     */
    public function __invoke(string $webhookSubscriptionId): View|Response|RedirectResponse
    {
        $subscription = $this->api->readWebhookSubscription($webhookSubscriptionId);
        if (! $subscription instanceof WebhookSubscription) {
            return $this->answers->unreadable($subscription, 'readWebhookSubscription', 'Outgoing webhook');
        }

        return $this->views->make('admin.hooks.subscription', [
            'subscription' => $subscription,
            'mayManage' => $this->permissions->holds(PermissionKey::SystemWebhookSubscriptionManage),
            'mayReadDeliveries' => $this->permissions->holds(PermissionKey::SystemWebhookDeliveryView),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
