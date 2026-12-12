<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\NoShows;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\OrganizationTime;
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
 * `GET /admin/noShows`: the No-shows page (docs/design.md EVT-21, ADM-1, listRegistrationBlocks), the
 * blocks from registering that missed classes called for, the newest first, drawn from what the list
 * declares ({@see BlockList}): its address is read by the list's reader, and the API is asked with that,
 * paged by its cursor. Over the list stands the list's bar ({@see ListBars}): Views, with the built-in
 * views Waiting and Active, the Status filter and Clear all. An address the reader had to mend is
 * answered with a redirect to the address as mended. A row leads to the block's page. A refusal of the
 * list is the refused page.
 */
final readonly class ListBlocks
{
    /** The page's title. */
    public const string TITLE = 'No-shows';

    /**
     * @param  BlockList  $blocks  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  OrganizationTime  $time  The organization's time zone, which a day is shown in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private BlockList $blocks,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the status and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(BlockList::ROUTE, BlockList::OPERATION);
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
        $blocks = $this->blocks->page($query);
        if ($blocks instanceof Refusal) {
            return $this->pages->refusedPage($blocks, 'listRegistrationBlocks', self::TITLE);
        }

        return new Response($this->views->make('admin.noShows.index', [
            'blocks' => $blocks,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
            'zone' => $this->time->zone(),
        ])->render());
    }
}
