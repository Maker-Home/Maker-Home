<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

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
 * `GET /admin/violationTypes`: the Violation types page (docs/design.md VIO-1, VIO-10, ADM-1,
 * listViolationTypes). The card Thresholds says the points at which the board is asked to suspend a person
 * and to end their membership ({@see ViolationThresholds}), with Edit in its head, a form of two fields that
 * opens in a modal ({@see ShowThresholds}). The card Violation types is a page of the API's list, by name,
 * under the list's bar ({@see ViolationTypeList}), with Deleted alone, shown from the start, and its built-in
 * view: the types offered, or the retired ones alone where it asks. A retired type is greyed, "Retired", with
 * no Edit or Delete. New violation type leads to the new type's page, which is its form
 * ({@see ShowCreateViolationType}); Edit leads to the type's page ({@see ShowViolationType}); Delete, which
 * retires it, asks first. Each is drawn disabled for a person who may not make its call. The page reads the
 * list's bar, the two settings and the list together.
 */
final readonly class ListViolationTypes
{
    /** The page's title. */
    public const string TITLE = 'Violation types';

    /** The part of the Thresholds card, which Save of its form redraws. */
    public const string THRESHOLDS = 'violationThresholds';

    /** The part of the list, which Delete redraws. */
    public const string ROWS = 'violationTypesList';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ViolationTypeList  $types  The list's call to the API.
     * @param  ViolationThresholds  $thresholds  The two thresholds.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ViolationTypeList $types,
        private ViolationThresholds $thresholds,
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
        $list = $this->lists->named(ViolationTypeList::ROUTE, ViolationTypeList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $this->bars->ask($list, $query);
        $this->thresholds->ask();
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $types = $this->types->page($query);
        if ($types instanceof Refusal) {
            return $this->pages->refusedPage($types, ViolationTypeList::OPERATION, self::TITLE);
        }

        return new Response($this->views->make('admin.violations.types', [
            'types' => $types,
            'bar' => $bar,
            'kept' => $query->withoutPage(),
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'suspendAt' => $this->thresholds->suspend(),
            'endAt' => $this->thresholds->end(),
        ])->render());
    }
}
