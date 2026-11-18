<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages/{pageId}/edit`: the form that changes a page (docs/design.md CNT-1, readManagedDocument),
 * starting from the page as it stands, with its files listed, each with the mark that puts it in the
 * text ({@see PageForm}). It carries the version it was drawn from, so a change someone else saved
 * meanwhile is refused and not overwritten.
 */
final readonly class ShowEditPage
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PageForm  $form  The form.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     */
    public function __construct(
        private ApiClient $api,
        private PageForm $form,
        private AdminAnswers $pages,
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
            return $this->pages->refusedPage($page, 'readManagedDocument', 'Edit the page');
        }

        return $this->form->draw($page, PageInput::fromPage($page), false, null, $page->version);
    }
}
