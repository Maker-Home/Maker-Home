<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiClient;
use App\ApiClient\WebhookSubscription;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenAnswers;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/webhooks/{webhookSubscriptionId}`: one outgoing webhook subscription's page, which is its form
 * (docs/design.md INT-8, ADM-1, readWebhookSubscription), under its head. Opened from the list of outgoing
 * webhooks, whose address its link carries ({@see WebhookSubscriptionList}), it steps through that list
 * (readWebhookSubscriptionNeighbors); opened from another page of the admin screens, Back alone leads there
 * ({@see OpenedFrom}); opened any other way, Back alone leads to Outgoing webhooks.
 *
 * Its one section holds its own fields, open and filled in, which the head's Save sends
 * ({@see ChangeWebhookSubscription}): its URL, the events it is told of and whether it carries personal data.
 * When it was added, changed and last delivered to stand there as text, and a link to its deliveries, drawn
 * disabled with the kit's words for a person who may not read them. A person who may not change subscriptions
 * sees the fields and Save disabled with the kit's words; a person known not to hold the permission to export
 * personal data sees the personal-data tick so ({@see PersonalDataTick}). More holds Remove the webhook. The
 * signing secret is never here: the API shows it once, when it is made or the URL changes.
 */
final readonly class ShowWebhookSubscription
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'subscriptionForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'subscriptionHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'subscriptionDetails';

    /** The parts Discard redraws: the head and the part that holds the form, drawn again from the subscription as it stands. */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Outgoing webhooks';

    /**
     * @param  ApiClient  $api  The API.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenAnswers  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  CurrentPerson  $person  Whether the person may change the subscription, and export personal data.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(
        private ApiClient $api,
        private Factory $views,
        private IntegrationScreenAnswers $answers,
        private AdminFeedback $feedback,
        private CurrentPerson $person,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of the form left.
     * @param  string  $webhookSubscriptionId  The subscription's id.
     */
    public function __invoke(Request $request, string $webhookSubscriptionId): View|Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $subscription = $this->api->readWebhookSubscription($webhookSubscriptionId);
        if (! $subscription instanceof WebhookSubscription) {
            return $this->answers->unreadable($subscription, 'readWebhookSubscription', 'Outgoing webhook');
        }
        $mayChange = $this->person->mayCall('changeWebhookSubscription');

        return $this->views->make('admin.hooks.subscription', [
            'subscription' => $subscription,
            'refusal' => $this->feedback->refusal(),
            'fieldsOpen' => $mayChange,
            'saveWhyOff' => $mayChange ? null : NoPermission::WORDS,
            'exportNotPermitted' => PersonalDataTick::knownNotPermitted($this->person, 'changeWebhookSubscription'),
            'etag' => RecordTags::forForm($request, null, $subscription->etag),
            // The neighbors are read once the subscription is given, and only where the list opened it.
            'steps' => $this->stepping->steps($request, WebhookSubscriptionList::ROUTE, WebhookSubscriptionList::OPERATION, $webhookSubscriptionId, 'admin.webhooks.show', 'webhookSubscriptionId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(WebhookSubscriptionList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
        ]);
    }
}
