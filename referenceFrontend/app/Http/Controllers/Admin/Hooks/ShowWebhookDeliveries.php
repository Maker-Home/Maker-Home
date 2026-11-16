<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\HookName;
use App\ApiClient\WebhookDeliveryList;
use App\ApiClient\WebhookDeliveryState;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The delivery log of the outgoing webhooks (docs/design.md ADM-5, INT-8, OPS-4), by
 * `listWebhookDeliveries`: each delivery with its tries and where it stands, filtered by subscription,
 * state and hook as the operation takes them, a page at a time. The operation asks for a recent
 * reauthentication; without one the page is drawn under the dialog that confirms it is you, and is opened again
 * once the reauthentication is given.
 */
final readonly class ShowWebhookDeliveries
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page, or the reauthentication.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `webhookSubscriptionId`, `state`, `hookName` and `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $subscriptionId = FormInput::query($request, 'webhookSubscriptionId');
        $state = WebhookDeliveryState::tryFrom(FormInput::query($request, 'state') ?? '');
        $hookName = HookName::tryFrom(FormInput::query($request, 'hookName') ?? '');
        $filters = array_filter(['webhookSubscriptionId' => $subscriptionId, 'state' => $state?->value, 'hookName' => $hookName?->value]);
        $answer = $this->api->listWebhookDeliveries($subscriptionId, $state, $hookName, FormInput::query($request, 'cursor'));
        if (! $answer instanceof WebhookDeliveryList) {
            return $this->answers->unreadable($answer, 'listWebhookDeliveries', 'Webhook deliveries', new ReauthenticationFor([], $request));
        }

        return $this->views->make('admin.hooks.deliveries', [
            'deliveries' => $answer->items,
            'subscriptionId' => $subscriptionId,
            'state' => $state,
            'hookName' => $hookName,
            'firstPage' => $this->urls->route('admin.webhookDeliveries', $filters),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route('admin.webhookDeliveries', [...$filters, 'cursor' => $answer->nextCursor]),
        ]);
    }
}
