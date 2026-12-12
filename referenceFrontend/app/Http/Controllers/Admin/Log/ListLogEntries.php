<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Log;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\SystemScreenResponses;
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
 * `GET /admin/log`: the stored log searched (listLogEntries, docs/design.md LOG-4, LOG-1, LOG-2, R107,
 * ADM-1), without access to the server, drawn from what the list declares ({@see LogList}): its address is
 * read by the list's reader, and the API is asked with that, each day as the moment it begins in the
 * organization's time zone, paged by its cursor. Over the lines stands the list's bar ({@see ListBars}):
 * the bar's one form, with When, Level, Request id, Done by and Add filter, sent by its one Apply; then
 * Clear all. A link to one line opens it by its id, each line's time linking to it. An address the reader
 * had to mend is answered with a redirect to the address as mended before anything is read for the bar.
 * Reading it asks for a reauthentication given in the last few minutes: when the API says one is needed,
 * the page is drawn refused, with its status, under the dialog that confirms it is you, whose answer opens
 * this page again with the same search. Any refusal is shown above the lines in the API's words, on a page
 * answered with the status that refusal has on every screen ({@see AdminResponses::statusOf()}).
 */
final readonly class ListLogEntries
{
    /**
     * @param  LogList  $entries  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  SystemScreenResponses  $responses  Asks for the reauthentication when the API needs one.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LogList $entries,
        private ListRegistry $lists,
        private ListBars $bars,
        private SystemScreenResponses $responses,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page, or the way to the reauthentication it needs.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(LogList::ROUTE, LogList::OPERATION);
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
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $entries = $this->entries->page($query);
        $refused = $entries instanceof Refusal ? $this->refusals->forPerson($entries, LogList::OPERATION) : null;
        if ($refused !== null && $refused->code === RefusalCode::ReauthenticationNeeded->value) {
            $toReauthentication = $this->responses->reauthenticationForPage($refused, LogList::OPERATION, [], $request);
            if ($toReauthentication instanceof RedirectResponse) {
                return $toReauthentication;
            }
            $refused = $toReauthentication;
        }

        return new Response($this->views->make('admin.log.index', [
            'entries' => $entries instanceof Refusal ? null : $entries,
            'listRefusal' => $refused,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
