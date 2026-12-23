<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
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
 * `GET /admin/affiliation-types`: the affiliation types for a lower price, by name and paged by the API's
 * cursor, under the list's bar (MEM-23, ADM-1).
 *
 * The types offered are listed, or the retired ones alone where the bar asks. A retired type is listed
 * greyed, with no Rename or Delete. New, Rename and Delete are each drawn disabled for a person who may not
 * make its call.
 */
final readonly class ListAffiliationTypes
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  AffiliationTypeList  $types  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page for a refusal.
     */
    public function __construct(
        private CurrentPerson $access,
        private AffiliationTypeList $types,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the bar's filter and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(AffiliationTypeList::ROUTE, AffiliationTypeList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $types = $this->types->page($query);
        if ($types instanceof Refusal) {
            return $this->pages->refusedPage($types, 'listAffiliationTypes', 'Affiliations');
        }

        return new Response($this->views->make('admin.affiliations.types', [
            'types' => $types,
            'bar' => $bar,
            'kept' => $query->withoutPage(),
            'cursor' => $query->get(ListDeclaration::CURSOR),
        ])->render());
    }
}
