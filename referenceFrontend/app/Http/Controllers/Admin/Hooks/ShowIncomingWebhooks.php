<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hooks;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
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
 * `GET /admin/incomingWebhooks`: the log of incoming webhooks (docs/design.md OPS-13, INT-9, ADM-5, ADM-1,
 * listIncomingWebhooks), every call a plugin's outside system made and where its processing stands, drawn
 * from what the list declares ({@see IncomingWebhookList}): its address is read by the list's reader, and
 * the API is asked with that, paged by its cursor. Over the calls stands the list's bar ({@see ListBars}):
 * Views, with the built-in views; then the bar's one form, with Status and Plugin, sent by its one Apply;
 * then Clear all. An address the reader had to mend is answered with a redirect to the address as mended
 * before anything is read for the bar. The plugins are read once for the page ({@see PluginChoices}): the
 * bar's Plugin offers those that receive calls, and the rows name each plugin from the same read. The
 * operation asks for a recent reauthentication: without one the page is drawn under the dialog that
 * confirms it is you, and is opened again once it is given. Any other refusal, a filter the API finds at
 * fault among them, is shown above the calls in the API's words, on a page answered with the status that
 * refusal has on every screen ({@see AdminResponses::statusOf()}). The page says how many of the calls it
 * is filtered to wait for a sender that could not be asked, and since when: such a call waits to be
 * asked again, and an admin may give it up.
 */
final readonly class ShowIncomingWebhooks
{
    /**
     * @param  IncomingWebhookList  $calls  The list's calls to the API.
     * @param  PluginChoices  $plugins  The plugins, read once for the page.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private IncomingWebhookList $calls,
        private PluginChoices $plugins,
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
        $list = $this->lists->named(IncomingWebhookList::ROUTE, IncomingWebhookList::OPERATION);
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
        $calls = $this->calls->page($query);
        $refused = null;
        if ($calls instanceof Refusal) {
            $refused = $this->reauthentications->roundTrip($this->refusals->forPerson($calls, IncomingWebhookList::OPERATION), IncomingWebhookList::OPERATION, [], $request);
            if ($refused instanceof RedirectResponse) {
                return $refused;
            }
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.hooks.incoming', [
            'calls' => $calls instanceof Refusal ? null : $calls,
            'names' => $this->plugins->names(),
            'listRefusal' => $refused,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
