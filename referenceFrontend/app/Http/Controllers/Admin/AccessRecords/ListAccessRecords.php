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
 * `GET /admin/access-records`: the access record, newest first, under its list's bar (ACC-13, SEC-8, ADM-1).
 *
 * The operation asks a recent reauthentication: without one the page is drawn under the dialog that confirms
 * it is you, and opened again once it is given. An address the list's reader had to mend is answered with a
 * redirect to the address as mended before anything is read. Any other refusal, a filter the API finds at
 * fault among them, is shown above the checks in the API's words, with the status that refusal has on every
 * screen. Each person, tool, area and piece of hardware is drawn as the API answered it, and one it gave as
 * null is not shown; the server alone limits a steward to their area.
 */
final readonly class ListAccessRecords
{
    /**
     * @param  AccessRecordList  $records  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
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
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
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
