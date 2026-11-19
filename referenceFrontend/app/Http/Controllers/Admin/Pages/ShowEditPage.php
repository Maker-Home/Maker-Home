<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/pages/{pageId}/edit`: the form that changes a page (docs/design.md CNT-1, readDocument),
 * starting from the page as it stands, with its files listed, each with the mark that puts it in the
 * text ({@see PageForm}). It carries the version it was drawn from, so a change someone else saved
 * meanwhile is refused and not overwritten, and the idempotency key a new version is published under, so a
 * second press publishes no second version.
 */
final readonly class ShowEditPage
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PageForm  $form  The form.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     */
    public function __construct(
        private ApiClient $api,
        private PageForm $form,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $pageId  The page's id, from the path.
     */
    public function __invoke(Request $request, string $pageId): Response
    {
        // The list and the reads answer anyone what they may read, so the screen opens only for a role that reads every page, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, 'Edit the page');
        if ($unopened !== null) {
            return $unopened;
        }
        $page = $this->api->readDocument($pageId);
        if ($page instanceof Refusal) {
            return $this->pages->refusedPage($page, 'readDocument', 'Edit the page');
        }

        return $this->form->draw($page, PageInput::fromPage($page), false, $this->keys->forForm($request, PageForm::FORM), $page->version);
    }
}
