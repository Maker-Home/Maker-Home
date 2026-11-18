<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages/{pageId}/files/new`: the form that adds a file to a page (docs/design.md CNT-3,
 * CNT-4, readManagedDocument): the file, and the name it is put at, which is the file's own name where none
 * is given. The page's files are listed, since a file added at a name the page already has replaces
 * that file and keeps its place in the text. A form's own page, which the page opens in a modal.
 */
final readonly class ShowAddPageFile
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $pageId  The page's id, from the path.
     */
    public function __invoke(string $pageId): Response
    {
        $page = $this->api->readManagedDocument($pageId);
        if ($page instanceof Refusal) {
            return $this->pages->refusedPage($page, 'readManagedDocument', 'Add a file');
        }

        return new Response($this->views->make('admin.pages.addFile', ['page' => $page])->render());
    }
}
