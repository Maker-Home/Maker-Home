<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Closures;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\Closures\ClosurePermission;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/closures`: the closures, newest first, a page at a time (listClosures, docs/design.md
 * EVT-27, ADM-1), as the list declares itself ({@see ClosureList}): a table of From, Until, Reason and
 * Status, each row leading to its closure's page with the list's address, so that page steps through the
 * list. Declare a closure is drawn disabled where the person may not declare one
 * ({@see ClosurePermission}). An address the list's reader had to mend is answered with a redirect to the
 * address as mended. It makes one call.
 */
final readonly class ListClosures
{
    /** The page's title. */
    public const string TITLE = 'Closures';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ClosureList  $closures  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  ClosurePermission  $permission  Whether the person may declare one.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ClosureList $closures,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $responses,
        private ClosurePermission $permission,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(ClosureList::ROUTE, ClosureList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $closures = $this->closures->page($query);
        if ($closures instanceof Refusal) {
            return $this->responses->refusedPage($closures, 'listClosures', self::TITLE);
        }

        return new Response($this->views->make('admin.closures.index', [
            'closures' => $closures,
            'from' => $this->bars->from($list, $query),
            'declareRefused' => $this->permission->refused('declareClosure'),
        ])->render());
    }
}
