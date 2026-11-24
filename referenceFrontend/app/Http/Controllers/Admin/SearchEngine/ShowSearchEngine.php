<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\SearchEngine;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\SearchGroup;
use App\ApiClient\SearchGroupState;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/searchEngine`: how search stands (readSearchState, docs/design.md ADM-13, R602): working,
 * not working or not set up, and for each type of record how many there are beside how many the search
 * copy holds. A person who may rebuild the copy is offered a rebuild of each type and of all of them, each
 * behind an "are you sure". Nothing of the copy itself is shown (ADM-14).
 *
 * Each rebuild acts in place (public/assets/parts.js) and redraws how search stands with its table
 * ({@see INDEX}). What it started is said as the notice; a refusal of a type's Rebuild is drawn beside
 * it, and a refusal of Rebuild all at the top of that part.
 */
final readonly class ShowSearchEngine
{
    /** The part that holds how search stands and its table of types, which every rebuild redraws. */
    public const string INDEX = 'searchIndex';

    /** The field of a type's Rebuild that names the type, kept for the page a refusal comes back to. */
    public const string GROUP = 'group';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the person may rebuild.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  What a rebuild left.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what a refused rebuild kept.
     */
    public function __invoke(Request $request): Response
    {
        $state = $this->api->readSearchState();
        if ($state instanceof Refusal) {
            return $this->pages->refusedPage($state, 'readSearchState', 'Search');
        }

        $refusal = $this->feedback->refusal();
        $refusedFor = $request->old(self::GROUP);
        $shown = array_map(static fn (SearchGroupState $row): string => $row->group instanceof SearchGroup ? $row->group->value : $row->group, $state->groups);
        $besideRow = $refusal !== null && is_string($refusedFor) && in_array($refusedFor, $shown, true) ? $refusedFor : null;

        return new Response($this->views->make('admin.searchEngine.index', [
            'state' => $state,
            'mayRebuild' => $this->access->holds(PermissionKey::SystemSearchStateRebuild),
            'done' => $this->feedback->notice(),
            'refusal' => $besideRow === null ? $refusal : null,
            'rowRefusal' => $besideRow === null ? null : $refusal,
            'refusedFor' => $besideRow,
        ])->render());
    }
}
