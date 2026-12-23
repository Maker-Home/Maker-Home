<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Categories;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/categories`: the categories of session, by name and paged by the API's cursor (EVT-29).
 *
 * A retired category is on no page, as the API answers. The list is public, so anyone signed in reads it
 * here; New, Rename and Retire are each drawn disabled for a person who may not make its call.
 */
final readonly class ListCategories
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  AdminResponses  $pages  The page for a refusal.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $cursor = FormInput::query($request, 'cursor');
        $categories = $this->pool->listCategories($cursor, returnTotalSize: true)->answer();
        if ($categories instanceof Refusal) {
            return $this->pages->refusedPage($categories, 'listCategories', 'Categories');
        }

        return new Response($this->views->make('admin.categories.index', [
            'categories' => $categories,
            'cursor' => $cursor,
        ])->render());
    }
}
