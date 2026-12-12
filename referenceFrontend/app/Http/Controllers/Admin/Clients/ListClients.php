<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/clients`: the frontends and apps registered to send people to the sign-in pages
 * (docs/design.md API-14, ADM-1), a page at a time, drawn from what the list declares ({@see AppList}): its
 * address is read by the list's reader, which keeps its page and drops the rest. Each app's name leads to its
 * page with the list's address, so the page steps through the list. Registering one is drawn enabled where
 * the person may call registerClient.
 */
final readonly class ListClients
{
    /** The page's title. */
    public const string TITLE = 'Apps';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  AppList  $apps  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private AppList $apps,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(AppList::ROUTE, AppList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $clients = $this->apps->page($query);
        if ($clients instanceof Refusal) {
            return $this->responses->refusedPage($clients, 'listClients', self::TITLE);
        }

        return new Response($this->views->make('admin.clients.index', [
            'clients' => $clients,
            'from' => $this->bars->from($list, $query),
        ])->render());
    }
}
