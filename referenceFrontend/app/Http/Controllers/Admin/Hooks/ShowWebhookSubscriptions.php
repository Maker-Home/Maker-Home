<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\WebhookSubscriptionList;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The outgoing webhook subscriptions (docs/design.md ADM-5, INT-8), by `listWebhookSubscriptions`, a
 * page at a time: each address, the hooks it is sent, whether it carries personal data and when it was
 * last delivered to. A person the API says may manage them is offered a new one.
 */
final readonly class ShowWebhookSubscriptions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  CurrentPerson  $permissions  Whether to offer a new subscription.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private CurrentPerson $permissions,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $answer = $this->api->listWebhookSubscriptions(cursor: FormInput::query($request, 'cursor'));
        if (! $answer instanceof WebhookSubscriptionList) {
            return $this->answers->unreadable($answer, 'listWebhookSubscriptions', 'Outgoing webhooks');
        }

        return $this->views->make('admin.hooks.subscriptions', [
            'subscriptions' => $answer->items,
            'firstPage' => $this->urls->route('admin.webhooks'),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route('admin.webhooks', ['cursor' => $answer->nextCursor]),
            'mayManage' => $this->permissions->holds(PermissionKey::SystemWebhookSubscriptionManage),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
