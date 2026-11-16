<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\SearchEngine;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/searchEngine`: how search stands (readSearchState, docs/design.md ADM-13, R602): working,
 * not working or not set up, and for each type of record how many there are beside how many the search
 * copy holds. A person who may rebuild the copy is offered a rebuild of each type and of all of them, each
 * behind an "are you sure". Nothing of the copy itself is shown (ADM-14).
 */
final readonly class ShowSearchEngine
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the person may rebuild.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $state = $this->api->readSearchState();
        if ($state instanceof Refusal) {
            return $this->pages->refusedPage($state, 'readSearchState', 'Search');
        }

        return new Response($this->views->make('admin.searchEngine.index', [
            'state' => $state,
            'mayRebuild' => $this->access->holds(PermissionKey::SystemSearchManage),
        ])->render());
    }
}
