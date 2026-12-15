<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Categories;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/categories/{categoryId}/rename`: the form that renames a category (docs/design.md EVT-29), with the name
 * it has now, as the API's list answers it ({@see CategoryOnList}). The list opens it in a modal, and it is a
 * page of its own with script off. A category on no page of the list is the not-found page.
 */
final readonly class ShowRenameCategory
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  CategoryOnList  $categories  Finds the category.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private CategoryOnList $categories,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $categoryId  The category's id, from the path.
     *
     * @throws NotFoundHttpException When no page of the list holds the category.
     */
    public function __invoke(string $categoryId): Response
    {
        $this->access->token();
        $category = $this->categories->find($categoryId);
        if ($category instanceof Refusal) {
            return $this->pages->refusedPage($category, 'listCategories', 'Rename the category');
        }
        if ($category === null) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.categories.rename', ['category' => $category])->render());
    }
}
