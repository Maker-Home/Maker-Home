<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages/{pageId}/versions`: every version of a page, the first first, a page of the API's
 * list at a time (docs/design.md CNT-4, listDocumentVersions), deleted pages' versions included. Each row
 * is a link to the version, read only, with its title, how many files it held, who made it and when. The page's title heads the list, from the page as it stands
 * (readDocument).
 */
final readonly class ListPageVersions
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
     * @param  Request  $request  The request, with the list's cursor.
     * @param  string  $pageId  The page's id, from the path.
     */
    public function __invoke(Request $request, string $pageId): Response
    {
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every page, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, 'Versions');
        if ($unopened !== null) {
            return $unopened;
        }
        $page = $this->api->readDocument($pageId);
        if ($page instanceof Refusal) {
            return $this->pages->refusedPage($page, 'readDocument', 'Versions');
        }
        $cursor = FormInput::query($request, 'cursor');
        $versions = $this->api->listDocumentVersions($pageId, $cursor);
        if ($versions instanceof Refusal) {
            return $this->pages->refusedPage($versions, 'listDocumentVersions', 'Versions');
        }

        return new Response($this->views->make('admin.pages.versions', [
            'page' => $page,
            'versions' => $versions,
            'cursor' => $cursor,
        ])->render());
    }
}
