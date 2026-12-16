<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\ApiPool;
use App\ApiClient\WebhookDelivery;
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
 * `GET /admin/webhook-deliveries/{webhookDeliveryId}`: one delivery to an outgoing webhook (docs/design.md
 * INT-8, ADM-5, ADM-1), by `readWebhookDelivery`, a record's page with no field of its own under its head:
 * what was sent, the hook's ids and the fields that changed; and its attempts. The operation asks for a recent reauthentication, as the log does, so the
 * delivery is read first, and the dialog drawn where it is asked, before its neighbors. Opened from the
 * delivery log, whose address its link carries ({@see WebhookDeliveryList}), it steps through that log as it
 * was filtered, kept to one outgoing webhook where that webhook's page opened the log
 * (readWebhookDeliveryNeighbors); opened from another page of the admin screens, Back alone leads there
 * ({@see OpenedFrom}); opened any other way, Back alone leads to Webhook deliveries.
 *
 * Resend, the page's one act, stands where Save would, drawn disabled with the kit's words for a person the
 * API says may not resend; it acts in place (public/assets/parts.js), redrawing the head, with the state and
 * a new key, and the attempts ({@see self::PARTS}), and keeps where the page was opened from.
 */
final readonly class ShowWebhookDelivery
{
    /** The parts Resend redraws: the head, with the state and Resend's new key, and the attempts. */
    public const string PARTS = 'deliveryHead deliveryAttempts';

    /** What Back says where the page was not opened from the log. */
    public const string BACK_TO = 'Webhook deliveries';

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
     * @param  string  $webhookDeliveryId  The delivery's id.
     */
    public function __invoke(Request $request, string $webhookDeliveryId): View|Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->access->token();
        $delivery = $this->pool->readWebhookDelivery($webhookDeliveryId)->answer();
        if (! $delivery instanceof WebhookDelivery) {
            return $this->responses->unreadable($delivery, 'readWebhookDelivery', 'Webhook delivery', new ReauthenticationFor(['webhookDeliveryId' => $webhookDeliveryId], $request));
        }

        return $this->views->make('admin.hooks.delivery', [
            'delivery' => $delivery,
            'faults' => FormFaults::fromSession($request->session()),
            'notice' => $this->feedback->notice(),
            // The neighbors are read once the delivery is given, and only where the log opened it.
            'steps' => $this->stepping->steps($request, WebhookDeliveryList::ROUTE, WebhookDeliveryList::OPERATION, $webhookDeliveryId, 'admin.webhookDeliveries.show', 'webhookDeliveryId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(WebhookDeliveryList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
        ]);
    }
}
