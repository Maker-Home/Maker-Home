<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\EventCategories;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/eventCategories`: the categories of event (docs/design.md EVT-29, listEventCategories), by
 * name and paged by the API's cursor, as a table that stacks on a phone. A retired category is on no page,
 * as the API answers. The list is public, so anyone signed in reads it here; New, Rename and Retire are
 * offered only to a person the API says holds the permission that manages categories.
 */
final readonly class ListEventCategories
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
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
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $categories = $this->api->listEventCategories($cursor);
        if ($categories instanceof Refusal) {
            return $this->pages->refusedPage($categories, 'listEventCategories', 'Event categories');
        }

        return new Response($this->views->make('admin.eventCategories.index', [
            'categories' => $categories,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::EventsCategoryManage),
        ])->render());
    }
}
