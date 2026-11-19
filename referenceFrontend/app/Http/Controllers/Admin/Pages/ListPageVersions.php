<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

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
 * `GET /admin/pages/{pageId}/versions`: every version of a page, the first first, a page of the API's
 * list at a time (docs/design.md CNT-4, listDocumentVersions), deleted pages' versions included. Each row
 * is a link to the version, read only, with its title, how many files it held, who made it and when. The page's title heads the list, from the page as it stands
 * (readDocument). It is the Versions tab of the page, under the page's head with who can see it, Edit, Add file
 * and Delete, as its Overview draws them ({@see ShowPage}).
 */
final readonly class ListPageVersions
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  PageAudiences  $audiences  The name of the plan or role it is for, for its head.
     * @param  CurrentPerson  $access  What the person may do, for its head.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
        private PageAudiences $audiences,
        private CurrentPerson $access,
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
            'names' => $this->audiences->names([$page->audience]),
            'mayManage' => $this->access->holds(PermissionKey::MessagesDocumentManage),
            'versions' => $versions,
            'cursor' => $cursor,
        ])->render());
    }
}
