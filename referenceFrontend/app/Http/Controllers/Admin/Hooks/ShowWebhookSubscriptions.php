<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/webhooks`: the outgoing webhook subscriptions (docs/design.md ADM-5, ADM-1, INT-8), by
 * `listWebhookSubscriptions`, a page at a time, drawn from what the list declares
 * ({@see WebhookSubscriptionList}): its address is read by the list's reader, which keeps its page and drops
 * the rest. Each row is an address, the hooks it is sent and when it was last delivered to; the address leads to the subscription's page with the list's address, so the page steps
 * through the list. A person the API says may manage them is offered a new one, in a modal.
 */
final readonly class ShowWebhookSubscriptions
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  WebhookSubscriptionList  $subscriptions  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenResponses  $answers  A refused read as a page.
     * @param  AdminFeedback  $feedback  What the last form's call said.
     * @param  UrlGenerator  $urls  The pages' addresses.
     */
    public function __construct(
        private CurrentPerson $access,
        private WebhookSubscriptionList $subscriptions,
        private ListRegistry $lists,
        private ListBars $bars,
        private Factory $views,
        private IntegrationScreenResponses $answers,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(WebhookSubscriptionList::ROUTE, WebhookSubscriptionList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $answer = $this->subscriptions->page($query);
        if ($answer instanceof Refusal) {
            return $this->answers->unreadable($answer, WebhookSubscriptionList::OPERATION, 'Outgoing webhooks');
        }

        return $this->views->make('admin.hooks.subscriptions', [
            'subscriptions' => $answer->items,
            'listPage' => $answer,
            'from' => $this->bars->from($list, $query),
            'firstPage' => $this->urls->route(WebhookSubscriptionList::ROUTE),
            'previousPage' => $answer->previousCursor === null ? null : $this->urls->route(WebhookSubscriptionList::ROUTE, [ListDeclaration::CURSOR => $answer->previousCursor]),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route(WebhookSubscriptionList::ROUTE, [ListDeclaration::CURSOR => $answer->nextCursor]),
            'refusal' => $this->feedback->refusal(),
            'notice' => $this->feedback->notice(),
        ]);
    }
}
