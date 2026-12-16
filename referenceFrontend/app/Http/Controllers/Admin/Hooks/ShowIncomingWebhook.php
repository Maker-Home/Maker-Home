<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiPool;
use App\ApiClient\IncomingWebhook;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\ReauthenticationFor;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/incoming-webhooks/{incomingWebhookId}`: one stored incoming webhook (docs/design.md OPS-13,
 * INT-9, ADM-1), by `readIncomingWebhook`, a record's page with no field of its own under its head, with what
 * was kept of the message, shown as plain text: it was written by an outside system, and can hold a payer's
 * address or a reference to a payment method. Where nothing of it is kept, the page says why: the call was
 * refused, what was kept was cleared, or it cannot be read now. The operation asks for a recent
 * reauthentication, so the message is read first, and the dialog drawn where it is asked, before its
 * neighbors. Opened from the log of incoming webhooks, whose address its link carries
 * ({@see IncomingWebhookList}), it steps through that log as it was filtered (readIncomingWebhookNeighbors);
 * opened from another page of the admin screens, Back alone leads there ({@see OpenedFrom}); opened any other
 * way, Back alone leads to Incoming webhooks.
 *
 * Retry, where something of the message is kept, stands where Save would; where the API says the call can be
 * given up now, More holds Give it up ({@see RefuseIncomingWebhook}), behind a confirm that says what it throws
 * away. Where neither applies the head draws no act and no More. Each is drawn disabled with the kit's words
 * for a person the API says may not replay. Each acts in place (public/assets/parts.js), redrawing the head,
 * with the state and what may still be pressed, how its processing stands and the message ({@see self::PARTS}),
 * and keeps where the page was opened from.
 */
final readonly class ShowIncomingWebhook
{
    /** The parts Retry and Give it up redraw: the head, with the state and its actions, the processing and the message, which giving it up may delete. */
    public const string PARTS = 'incomingHead incomingProcessing incomingMessage';

    /** What Back says where the page was not opened from the log. */
    public const string BACK_TO = 'Incoming webhooks';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page, or the reauthentication.
     * @param  AdminFeedback  $feedback  What the last replay said.
     * @param  Stepping  $stepping  The way to step through the log the page was opened from.
     * @param  UrlGenerator  $urls  The log, which Back leads to.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private AdminFeedback $feedback,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from.
     * @param  string  $incomingWebhookId  The stored call's id.
     */
    public function __invoke(Request $request, string $incomingWebhookId): View|Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $call = $this->pool->readIncomingWebhook($incomingWebhookId)->answer();
        if (! $call instanceof IncomingWebhook) {
            return $this->responses->unreadable($call, 'readIncomingWebhook', 'Incoming webhook', new ReauthenticationFor(['incomingWebhookId' => $incomingWebhookId], $request));
        }

        return $this->views->make('admin.hooks.incomingOne', [
            'call' => $call,
            'faults' => FormFaults::fromSession($request->session()),
            'notice' => $this->feedback->notice(),
            // The neighbors are read once the message is given, and only where the log opened it.
            'steps' => $this->stepping->steps($request, IncomingWebhookList::ROUTE, IncomingWebhookList::OPERATION, $incomingWebhookId, 'admin.incomingWebhooks.show', 'incomingWebhookId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(IncomingWebhookList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
        ]);
    }
}
