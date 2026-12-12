<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Broadcasts;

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
 * `GET /admin/broadcasts`: the Broadcasts page (docs/design.md MSG-4, ADM-1, listBroadcasts): a page of the
 * API's list, the newest first, each broadcast with its status, who ordered its send, when it is sent, and
 * how many it went to and reached, summed over its channels from the server's results. It is drawn from
 * what the list declares ({@see BroadcastsList}): its address is read by the list's reader, and the API is
 * asked with that. Over the list stands the list's bar ({@see ListBars}) with Status, sent by its Apply,
 * then Clear all. An address the reader had to mend is answered with a redirect to the address as mended.
 * Each row leads to its page with the list's address, so that page steps through the list. New broadcast leads to its page and is drawn disabled for a person who may not write broadcasts.
 */
final readonly class ListBroadcasts
{
    /** The page's title. */
    public const string TITLE = 'Broadcasts';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  BroadcastsList  $broadcasts  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private BroadcastsList $broadcasts,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(BroadcastsList::ROUTE, BroadcastsList::OPERATION);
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
        $broadcasts = $this->broadcasts->page($query);
        if ($broadcasts instanceof Refusal) {
            return $this->pages->refusedPage($broadcasts, 'listBroadcasts', self::TITLE);
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.broadcasts.index', [
            'broadcasts' => $broadcasts,
            'bar' => $bar,
            'from' => $this->bars->from($list, $query),
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
        ])->render());
    }
}
