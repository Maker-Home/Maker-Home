<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\MailingLists;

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
 * `GET /admin/mailingLists`: the Mailing lists page (docs/design.md MSG-3, MIG-25, ADM-1): a page of the API's
 * list as the list declares itself ({@see MailingListList}), each list with its type, how many it reaches now
 * and its status, its name a link to its page with the list's address, so that page steps through the list.
 * New mailing list leads to its page, and is drawn disabled where the person may not make one. Its pager
 * redraws the list in place ({@see self::PART}). An address the list's reader had to mend is answered with a
 * redirect to the address as mended. It opens only for a person whose role views the lists
 * ({@see AdminResponses::unlessRoleGives()}), since the API's list is open to anyone.
 */
final readonly class ListMailingLists
{
    /** The page's title. */
    public const string TITLE = 'Mailing lists';

    /** The part of the page the pager redraws: the list with its pager. */
    public const string PART = 'mailingListsList';

    /**
     * @param  MailingListList  $mailingLists  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar, and its address, which each row carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private MailingListList $mailingLists,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $unopened = $this->pages->unlessRoleGives('readMailingList', self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(MailingListList::ROUTE, MailingListList::OPERATION);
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
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $lists = $this->mailingLists->page($query);
        if ($lists instanceof Refusal) {
            return $this->pages->refusedPage($lists, 'listMailingLists', self::TITLE);
        }

        return new Response($this->views->make('admin.mailingLists.index', [
            'lists' => $lists,
            'bar' => $bar,
            'kept' => $query->withoutPage(),
            'from' => $bar->from,
        ])->render());
    }
}
