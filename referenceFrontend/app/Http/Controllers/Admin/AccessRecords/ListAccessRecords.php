<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\AccessRecords;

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
 * `GET /admin/accessRecords`: the access record (listAccessRecords, docs/design.md ACC-13, SEC-8, ADM-1),
 * newest first, drawn from what the list declares ({@see AccessRecordList}): its address is read by the
 * list's reader, and the API is asked with that, each day as the moment it begins in the organization's
 * time zone, paged by its cursor. Over the checks stands the list's bar ({@see ListBars}): Views, with the
 * saved views of the report `accessRecordList`; then the bar's one form, with When, Allowed, Reason, Action and Add
 * filter, sent by its one Apply; then Clear all. An address the
 * reader had to mend is answered with a redirect to the address as mended before anything is read for the
 * bar. The operation asks for a recent reauthentication: without one the page is drawn under the dialog
 * that confirms it is you, and is opened again once it is given. Any other refusal, a filter the API finds
 * at fault among them, is shown above the checks in the API's words, on a page answered with the status
 * that refusal has on every screen ({@see AdminResponses::statusOf()}). Each person, tool, area and piece of
 * hardware is drawn as the API answered it, and one it gave as null is not shown. The server alone limits
 * a steward to their area.
 */
final readonly class ListAccessRecords
{
    /**
     * @param  AccessRecordList  $records  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private AccessRecordList $records,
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
        $list = $this->lists->named(AccessRecordList::ROUTE, AccessRecordList::OPERATION);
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
        $records = $this->records->page($query);
        $refused = null;
        if ($records instanceof Refusal) {
            $refused = $this->reauthentications->roundTrip($this->refusals->forPerson($records, AccessRecordList::OPERATION), AccessRecordList::OPERATION, [], $request);
            if ($refused instanceof RedirectResponse) {
                return $refused;
            }
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.accessRecords.index', [
            'records' => $records instanceof Refusal ? null : $records,
            'listRefusal' => $refused,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
