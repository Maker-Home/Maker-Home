<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiPool;
use App\ApiClient\WebhookSubscription;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormFaults;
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
 * under its head, its URL and the events it is told of open and the rest as text, with Remove the webhook
 * in More (INT-8, ADM-1).
 *
 * Opened from the list of outgoing webhooks, it steps through that list; opened from another page of the
 * admin screens, Back alone leads there; opened any other way, Back alone leads to Outgoing webhooks. The
 * link to its deliveries is drawn disabled with the kit's words for a person who may not read them, and
 * the fields and Save for a person who may not change subscriptions. The signing secret is never here: the
 * API shows it once, when it is made or the URL changes.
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
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  CurrentPerson  $person  Whether the person may change the subscription.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private IntegrationScreenResponses $responses,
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
        $this->person->token();
        $subscription = $this->pool->readWebhookSubscription($webhookSubscriptionId)->answer();
        if (! $subscription instanceof WebhookSubscription) {
            return $this->responses->unreadable($subscription, 'readWebhookSubscription', 'Outgoing webhook');
        }
        $mayChange = $this->person->mayCall('changeWebhookSubscription');

        return $this->views->make('admin.hooks.subscription', [
            'subscription' => $subscription,
            'refusal' => FormFaults::fromSession($request->session())->refusalFor(self::FORM_ID),
            'fieldsOpen' => $mayChange,
            'saveWhyOff' => $mayChange ? null : NoPermission::WORDS,
            'etag' => RecordTags::forForm($request, self::FORM_ID, $subscription->etag),
            // The neighbors are read once the subscription is given, and only where the list opened it.
            'steps' => $this->stepping->steps($request, WebhookSubscriptionList::ROUTE, WebhookSubscriptionList::OPERATION, $webhookSubscriptionId, 'admin.webhooks.show', 'webhookSubscriptionId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(WebhookSubscriptionList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
        ]);
    }
}
