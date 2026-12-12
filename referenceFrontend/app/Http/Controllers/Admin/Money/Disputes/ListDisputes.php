<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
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
 * `GET /admin/disputes`: the Disputes page (docs/design.md PAY-11, W-16, ADM-1, listDisputes), the newest
 * first, a page of the API's list at a time, drawn from what the list declares ({@see DisputeList}): its
 * address is read by the list's reader, and the API is asked with that. Over the list stands the list's bar
 * ({@see ListBars}): Views, with the built-in view Open, the Open filter and Clear all. An address the reader
 * had to mend is answered with a redirect to the address as mended. Each row leads to its dispute's page. A
 * refusal of the list is the refused page.
 */
final readonly class ListDisputes
{
    /** The page's title. */
    public const string TITLE = 'Disputes';

    /**
     * @param  DisputeList  $disputes  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private DisputeList $disputes,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filter and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(DisputeList::ROUTE, DisputeList::OPERATION);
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
        $disputes = $this->disputes->page($query);
        if ($disputes instanceof Refusal) {
            return $this->pages->refusedPage($disputes, 'listDisputes', self::TITLE);
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.money.disputes.index', [
            'disputes' => $disputes,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
        ])->render());
    }
}
