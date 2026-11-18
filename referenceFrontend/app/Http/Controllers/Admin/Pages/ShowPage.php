<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentFile;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Portal\PageMarks;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages/{pageId}`: one page as it stands, whoever it is for (docs/design.md CNT-1, CNT-3,
 * CNT-4, readManagedDocument): who can see it, the version it stands at, its text drawn as members see it
 * from the server's marks into markup of the frontend's own, so nothing its writer typed becomes markup
 * (SEC-19), and its files, each a link that saves it, with the mark that puts it in the text. For a
 * person who may manage pages, and while the page is not deleted: Edit and Add file, each a form that
 * opens in a modal, Remove on each file and Delete, each behind a box that asks first. Versions leads to
 * every version of it.
 */
final readonly class ShowPage
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Page';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PageAudiences  $audiences  The name of the plan or role it is for.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PageAudiences $audiences,
        private CurrentPerson $access,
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
            return $this->pages->refusedPage($page, 'readManagedDocument', self::TITLE);
        }

        return new Response($this->views->make('admin.pages.show', [
            'page' => $page,
            'names' => $this->audiences->names([$page->audience]),
            'blocks' => PageMarks::blocks($page->body, array_map(static fn (DocumentFile $file): string => $file->id, $page->files)),
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $page->files), 'file', 'id'),
            'mayManage' => $this->access->holds(PermissionKey::MessagesDocumentManage) && $page->retiredAt === null,
        ])->render());
    }
}
