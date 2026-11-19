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
 * CNT-4, readDocument): who can see it, the version it stands at, its text drawn as members see it
 * from the server's marks into markup of the frontend's own, so nothing its writer typed becomes markup
 * (SEC-19), and its files, each a link that saves it, with the mark that puts it in the text. While the
 * page is not deleted: Edit and Add file, each a form that opens in a modal, Remove on each file and
 * Delete, each behind a box that asks first, and each drawn disabled for a person who may not manage
 * pages. Versions leads to every version of it.
 *
 * Edit's save, Add file's save and Remove act in place (public/assets/parts.js): Edit redraws the head,
 * what the page is and its text ({@see self::PAGE}); a file added or removed redraws the files and the
 * text, which shows them ({@see self::FILES}), with a refusal of Remove in the files' card. Delete goes on
 * to the list, a page of its own.
 */
final readonly class ShowPage
{
    /** The parts a change of the page redraws: the head, with its title and who can see it, what it is, and its text. */
    public const string PAGE = 'pageHead pageFacts pageBody';

    /** The parts a file added or removed redraws: the files, and the text that shows them. */
    public const string FILES = 'pageFiles pageBody';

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
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every page, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $page = $this->api->readDocument($pageId);
        if ($page instanceof Refusal) {
            return $this->pages->refusedPage($page, 'readDocument', self::TITLE);
        }

        return new Response($this->views->make('admin.pages.show', [
            'page' => $page,
            'names' => $this->audiences->names([$page->audience]),
            'blocks' => PageMarks::blocks($page->body ?? '', array_map(static fn (DocumentFile $file): string => $file->id, $page->files ?? [])),
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $page->files ?? []), 'file', 'id'),
            'mayManage' => $this->access->holds(PermissionKey::MessagesDocumentManage),
        ])->render());
    }
}
