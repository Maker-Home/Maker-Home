<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Announcements;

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
 * `GET /admin/announcements`: the Announcements page (docs/design.md MSG-12, ADM-1, listAnnouncements),
 * the newest start first, drawn from what the list declares ({@see AnnouncementList}): each announcement's
 * title, a link to its page, when it starts, when it ends and its status. Over the list stands the
 * list's bar ({@see ListBars}) with the Status filter. An address the reader had to mend is answered with a
 * redirect to the address as mended. Each row leads to its page with the list's address, so that page steps through the list. New announcement leads to its page and is drawn disabled for
 * a person who may not post announcements. A refusal of the list is the refused page.
 */
final readonly class ListAnnouncements
{
    /** The page's title. */
    public const string TITLE = 'Announcements';

    /**
     * @param  AnnouncementList  $announcements  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private AnnouncementList $announcements,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the status and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(AnnouncementList::ROUTE, AnnouncementList::OPERATION);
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
        $announcements = $this->announcements->page($query);
        if ($announcements instanceof Refusal) {
            return $this->pages->refusedPage($announcements, 'listAnnouncements', self::TITLE);
        }

        return new Response($this->views->make('admin.announcements.index', [
            'announcements' => $announcements,
            'bar' => $bar,
            'from' => $this->bars->from($list, $query),
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
        ])->render());
    }
}
