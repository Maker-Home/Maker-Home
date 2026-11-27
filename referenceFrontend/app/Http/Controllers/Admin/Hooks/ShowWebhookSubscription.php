<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\WebhookSubscription;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\IntegrationScreenAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * One outgoing webhook subscription (docs/design.md INT-8), by `readWebhookSubscription`, read-only, with
 * Edit, which opens the form that changes it ({@see ShowWebhookSubscriptionForm}), the confirm that
 * removes it and a link to its deliveries. The signing secret is never shown here: the API shows it
 * once, when it is made.
 */
final readonly class ShowWebhookSubscription
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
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
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
