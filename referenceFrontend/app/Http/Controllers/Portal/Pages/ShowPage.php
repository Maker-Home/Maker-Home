<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\DocumentFile;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Support\Portal\PageMarks;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/pages/{pageId}`: one page the person may read (docs/design.md POR-15, SEC-19, `readDocument`),
 * one call: its title, its text drawn from the server's marks into markup of the frontend's own, never as
 * markup the writer typed, so a script typed into a page shows as text, and its files, each a link that
 * saves it. A picture the text names is drawn from the frontend's own address for the file, one more call
 * each as the browser fetches it. A page the person is not among those it is for is refused in the API's
 * words, which name who it is for.
 */
final readonly class ShowPage
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $pageId  The page.
     */
    public function __invoke(string $pageId): Response
    {
        $page = $this->api->readDocument($pageId);
        if ($page instanceof Refusal) {
            return $this->answers->refusedPage($page, 'readDocument', ShowPages::TITLE);
        }

        return new Response($this->views->make('portal.pages.show', [
            'page' => $page,
            'blocks' => PageMarks::blocks($page->body ?? '', array_map(static fn (DocumentFile $file): string => $file->id, $page->files ?? [])),
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $page->files ?? []), 'file', 'id'),
        ])->render());
    }
}
