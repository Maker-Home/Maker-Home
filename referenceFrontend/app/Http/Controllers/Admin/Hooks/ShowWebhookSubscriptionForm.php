<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\WebhookSubscription;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/webhooks/{webhookSubscriptionId}/edit`: the one form that changes an outgoing webhook
 * subscription (docs/design.md INT-8), by `readWebhookSubscription`, a form's own page that Edit on the
 * subscription's page ({@see ShowWebhookSubscription}) opens in a modal. Its answer may show a new signing
 * secret once, so the form is always sent as a page of its own ({@see ChangeWebhookSubscription}), and a
 * refusal draws it again here with what was sent.
 */
final readonly class ShowWebhookSubscriptionForm
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  The form's refusal, drawn again with it.
     * @param  CurrentPerson  $permissions  Whether the person may change the webhook.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private CurrentPerson $permissions,
    ) {}

    /**
     * The form, holding the subscription's address, hooks and personal-data tick as it stands, or as
     * they were sent where the form comes back refused.
     *
     * @param  string  $webhookSubscriptionId  The subscription's id, from the path.
     */
    public function __invoke(string $webhookSubscriptionId): View|Response|RedirectResponse
    {
        $subscription = $this->api->readWebhookSubscription($webhookSubscriptionId);
        if (! $subscription instanceof WebhookSubscription) {
            return $this->answers->unreadable($subscription, 'readWebhookSubscription', 'Edit the webhook');
        }

        return $this->views->make('admin.hooks.subscriptionEdit', [
            'subscription' => $subscription,
            'mayChange' => $this->permissions->mayCall('changeWebhookSubscription'),
            'refusal' => $this->feedback->refusal(),
        ]);
    }
}
