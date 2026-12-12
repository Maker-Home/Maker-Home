<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiPool;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListFilter;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\PlaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/tools` and `GET /admin/areas`: the Tools page and the Areas page (docs/design.md ACC-29,
 * ACC-12, D284, D285). The Tools page is a page of the API's list by name, with each tool's area and its
 * status, drawn from what the list declares ({@see ToolList}): its address is read by the list's reader,
 * which keeps what the operation allows and drops the rest, and the API is asked with that, paged by its
 * cursor. Over it stands the list's bar ({@see ListBars}): Views, with the saved views of the report
 * `toolList`; then the bar's one form, with Area, In service and Deleted, sent by its one Apply; then Clear all. An address the reader had to mend is answered with a
 * redirect to the address as mended before anything is read for the bar. The Areas page has the bar too, with
 * Deleted alone, shown from the start, and its built-in view; it reads every area not retired, as its
 * forms do, or the retired ones alone where the bar asks, and draws them as their tree, each under the area it is inside, with its address, its
 * stewards where the person may see who holds roles, and its status. An area's steward is shown their own
 * area and what is inside it alone, as the API answers. Each row's name leads to its page, carrying the
 * list's address, so the page steps through the list ({@see ToolList}, {@see AreaList}). New tool and New
 * area lead to the new one's page. Delete, Stop access here and Allow access again are each drawn where the
 * person may make the call it makes. An area's Delete is drawn disabled, saying what is lacking, where the person may not move the tools in it or the
 * hardware at it, as far as they may see them (ACC-29, PRM-7).
 */
final readonly class ListPlaces
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Places  $places  The tools and areas.
     * @param  ToolList  $toolList  The list of tools' calls to the API.
     * @param  ListRegistry  $lists  The registered lists, the tools' among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private Places $places,
        private ToolList $toolList,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the Tools page's filters and cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $type = PlaceType::of($request);
        $tools = $type === HardwareLocationType::Tool;
        $bar = null;
        $from = [];
        $kept = [];
        $cursor = null;
        $page = ['items' => [], 'nextCursor' => null, 'previousCursor' => null];
        $toolPage = null;
        $list = $tools ? $this->lists->named(ToolList::ROUTE, ToolList::OPERATION) : $this->lists->named(AreaList::ROUTE, AreaList::OPERATION);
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
        $from = $bar->from;
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $kept = $query->withoutPage();
        $retired = $query->bool(ListFilter::RETIRED) === true;
        if ($tools) {
            $listed = $this->toolList->page($query);
            if ($listed instanceof Refusal) {
                return $this->pages->refusedPage($listed, Places::operation('list', $type), PlaceWords::plural($type));
            }
            $page = ['items' => array_map(PlaceShown::ofTool(...), $listed->items), 'nextCursor' => $listed->nextCursor, 'previousCursor' => $listed->previousCursor];
            $toolPage = $listed;
            $cursor = $query->get(ListDeclaration::CURSOR);
        }
        // The areas and their stewards, asked together and sent with the organization.
        $askedAreas = $tools ? null : Places::askAreas($this->pool, $retired);
        $askedStewards = ! $tools && $this->access->mayCall('listPermissionHolders') ? $this->places->askStewards() : null;
        $areas = $askedAreas === null ? [] : $this->places->allFrom($type, $askedAreas->answer(), $retired);
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, Places::operation('list', $type), PlaceWords::plural($type));
        }
        $stewards = null;
        if ($askedStewards !== null) {
            $stewards = $this->places->stewards($askedStewards);
            if ($stewards instanceof Refusal) {
                return $this->pages->refusedPage($stewards, 'listPermissionHolders', PlaceWords::plural($type));
            }
        }

        $retireWords = $tools || $retired || ! $this->access->mayCall('retireArea') ? [] : $this->retireWords($areas);
        if ($retireWords instanceof Refusal) {
            return $this->pages->refusedPage($retireWords, 'listHardware', PlaceWords::plural($type));
        }

        return new Response($this->views->make('admin.places.index', [
            'type' => $type,
            'places' => $page['items'],
            'tree' => $tools ? null : AreaTree::of($areas),
            'stewards' => $stewards,
            'nextCursor' => $page['nextCursor'],
            'previousCursor' => $page['previousCursor'],
            'toolPage' => $toolPage,
            'cursor' => $cursor,
            'bar' => $bar,
            'kept' => $kept,
            'from' => $from,
            'retireWords' => $retireWords,
        ])->render());
    }

    /**
     * For each area whose Delete is drawn disabled for what would move with it, the words it says, by
     * the area's id: the tools in it and the hardware at it are read only where the person may see them
     * and lacks the permission to move them.
     *
     * @param  list<PlaceShown>  $areas  The areas drawn.
     * @return array<string, string>|Refusal
     */
    private function retireWords(array $areas): array|Refusal
    {
        $mayMoveTools = $this->access->mayCall('changeTool');
        $mayMoveHardware = $this->access->mayCall('setHardwareLocation');
        $withTools = [];
        if (! $mayMoveTools && $this->access->mayCall('listTools')) {
            $all = $this->places->all(HardwareLocationType::Tool);
            if ($all instanceof Refusal) {
                return $all;
            }
            foreach ($all as $tool) {
                if (! $tool->retired && $tool->area !== null) {
                    $withTools[$tool->area->id] = true;
                }
            }
        }
        $withHardware = [];
        if (! $mayMoveHardware && $this->access->mayCall('listHardware')) {
            $ids = $this->places->areasWithHardware();
            if ($ids instanceof Refusal) {
                return $ids;
            }
            $withHardware = array_flip($ids);
        }
        $words = [];
        foreach ($areas as $area) {
            $lacking = PlaceWords::retireLacking(isset($withTools[$area->id]), isset($withHardware[$area->id]), $mayMoveTools, $mayMoveHardware);
            if ($lacking !== null) {
                $words[$area->id] = $lacking;
            }
        }

        return $words;
    }
}
