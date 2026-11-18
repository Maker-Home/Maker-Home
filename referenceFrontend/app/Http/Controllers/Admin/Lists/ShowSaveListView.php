<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Lists;

use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/listViews/new`: Save as new view, from the Views menu of a list's bar (docs/design.md ADM-1,
 * REP-3), a form's own page that the list opens in a modal. It takes a name and whether the view is
 * shared with everyone who can open the list, ticked to start, and saves the filters and order of the
 * list's address, which its query carries ({@see ListViewForms}). Cancel goes back to the list.
 */
final readonly class ShowSaveListView
{
    /** The page's title. */
    public const string TITLE = 'Save as new view';

    /**
     * @param  ListViewForms  $forms  The list the form saves a view of.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $pages  Blade.
     */
    public function __construct(
        private ListViewForms $forms,
        private IdempotencyKeys $keys,
        private Factory $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address in its query.
     */
    public function __invoke(Request $request): Response
    {
        $list = $this->forms->listOf($request);
        if ($list === null) {
            return $this->forms->noList(self::TITLE);
        }

        return new Response($this->pages->make('admin.lists.saveView', [
            'list' => $list->address,
            'back' => $this->forms->back($list),
            'idempotencyKey' => $this->keys->forForm($request, SaveListView::FORM),
        ])->render());
    }
}
