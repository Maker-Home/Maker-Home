<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/webhookDeliveries`: the delivery log of the outgoing webhooks (docs/design.md ADM-5, INT-8,
 * OPS-4, ADM-1, listWebhookDeliveries), each delivery with its tries and where it stands, drawn from what
 * the list declares ({@see WebhookDeliveryList}): its address is read by the list's reader, and the API is
 * asked with that, paged by its cursor. Over the deliveries stands the list's bar ({@see ListBars}): Views,
 * with the built-in views; then the bar's one form, with Status and What happened, sent by its one Apply;
 * then Clear all. The outgoing webhook a webhook's page sets has no pill and is said in a line of its own,
 * which clears it. An address the reader had to mend is answered with a redirect to the address as mended
 * before anything is read for the bar. The operation asks for a recent reauthentication: without one the
 * page is drawn under the dialog that confirms it is you, and is opened again once it is given. Any other
 * refusal is shown above the deliveries in the API's words, on a page answered with the status that
 * refusal has on every screen ({@see AdminResponses::statusOf()}).
 */
final readonly class ShowWebhookDeliveries
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  WebhookDeliveryList  $deliveries  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private WebhookDeliveryList $deliveries,
        private ListRegistry $lists,
        private ListBars $bars,
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(WebhookDeliveryList::ROUTE, WebhookDeliveryList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $deliveries = $this->deliveries->page($query);
        $refused = null;
        if ($deliveries instanceof Refusal) {
            $refused = $this->reauthentications->roundTrip($this->refusals->forPerson($deliveries, WebhookDeliveryList::OPERATION), WebhookDeliveryList::OPERATION, [], $request);
            if ($refused instanceof RedirectResponse) {
                return $refused;
            }
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.hooks.deliveries', [
            'deliveries' => $deliveries instanceof Refusal ? null : $deliveries,
            'listRefusal' => $refused,
            'bar' => $bar,
            'filtered' => array_diff_key($filters, [WebhookDeliveryList::WEBHOOK => true]) !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
