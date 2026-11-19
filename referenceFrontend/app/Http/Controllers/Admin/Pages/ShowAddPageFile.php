<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages/{pageId}/files/new`: the form that adds a file to a page (docs/design.md CNT-3,
 * CNT-4, readDocument): the file, and the name it is put at, which is the file's own name where none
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
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every page, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, 'Add a file');
        if ($unopened !== null) {
            return $unopened;
        }
        $page = $this->api->readDocument($pageId);
        if ($page instanceof Refusal) {
            return $this->pages->refusedPage($page, 'readDocument', 'Add a file');
        }

        return new Response($this->views->make('admin.pages.addFile', ['page' => $page])->render());
    }
}
