<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Lists;

use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What the forms of a list's saved views share (docs/design.md ADM-1, REP-3): Save view, Save as new
 * view, Share or Unshare, and Delete in the Views menu of a list's bar. Each carries the list's address
 * as it stands, its path and query without the page, in one field ({@see ListAddress::FIELD}), read here
 * by the registered lists, so only a list of this site with a report is ever a form's list; its filters and order are read
 * from it by the list's own reader, and the browser goes back to it after.
 */
final readonly class ListViewForms
{
    /** The name on the list's page of the forms of Save view, Share, Unshare and Delete, whose refusal it shows. */
    public const string FORM = 'listView';

    /** The field of Save view, Share, Unshare and Delete that names their view, so that after a refusal only that view's forms carry the tag that was sent. */
    public const string VIEW_FIELD = 'savedViewId';

    /** What a person reads where the address names no list of this site that keeps views. */
    private const string NO_LIST = 'This list was not found.';

    /** The shape of the open view's field: a saved view's id, or a built-in view's key. */
    private const string VIEW = '/^([A-Za-z0-9]{22,64}|built-in-[a-z0-9-]{1,80})$/';

    /**
     * @param  ListRegistry  $lists  The registered lists.
     * @param  UrlGenerator  $urls  The lists' addresses.
     * @param  AdminResponses  $answers  The refused page.
     */
    public function __construct(
        private ListRegistry $lists,
        private UrlGenerator $urls,
        private AdminResponses $answers,
    ) {}

    /**
     * The list a page or form names, in its query or its form, where it is a registered list with a report: its
     * route's one list with a report ({@see ListRegistry::add()}).
     *
     * @param  Request  $request  The request.
     * @return ?ListAddress Null for anything else.
     */
    public function listOf(Request $request): ?ListAddress
    {
        $address = $request->input(ListAddress::FIELD);
        foreach ($this->lists->allAt(is_string($address) ? $address : null) as $list) {
            if ($list->list->report !== null) {
                return $list;
            }
        }

        return null;
    }

    /**
     * The list's address as the browser goes back to it: the page left out, so the list opens at its start,
     * and the open view's id or key kept where the address names one ({@see ListDeclaration::VIEW}).
     *
     * @param  ListAddress  $list  The list.
     */
    public function back(ListAddress $list): string
    {
        return $this->backWith($list, $this->viewOf($list));
    }

    /**
     * The list's address as the browser goes back to it, the page left out, with this open view in place
     * of the one the address names: the view just saved, or none for the view just deleted. A list on a
     * record's page keeps the record in its path.
     *
     * @param  ListAddress  $list  The list.
     * @param  ?string  $view  The open view's id or key; null for none.
     */
    public function backWith(ListAddress $list, ?string $view): string
    {
        return $this->urls->route($list->list->routeName, [...$list->routeParameters, ...$list->query->withoutPage(), ...($view === null ? [] : [ListDeclaration::VIEW => $view])]);
    }

    /**
     * The open view the list's address names, where it has the shape of a view's id or key.
     *
     * @param  ListAddress  $list  The list.
     */
    public function viewOf(ListAddress $list): ?string
    {
        parse_str((string) parse_url($list->address, PHP_URL_QUERY), $query);
        $view = $query[ListDeclaration::VIEW] ?? null;

        return is_string($view) && preg_match(self::VIEW, $view) === 1 ? $view : null;
    }

    /**
     * The page for an address that names no list that keeps views.
     *
     * @param  string  $title  The page's title.
     */
    public function noList(string $title): Response
    {
        return $this->answers->shownRefusedPage(new ShownRefusal('notFound', self::NO_LIST), $title);
    }
}
