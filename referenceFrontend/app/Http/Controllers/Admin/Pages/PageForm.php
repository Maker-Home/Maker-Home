<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\DocumentContent;
use App\ApiClient\DocumentFile;
use App\Support\Portal\PageMarks;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The page form, drawn for a new page or for one that is changed (docs/design.md CNT-1): the title, the
 * text with the marks it may use listed under it, and who can see it, with the plans and roles to choose
 * from ({@see PageAudiences}). A page that is changed also lists its files, each with the mark that puts
 * it in the text. Drawn after Preview, it holds what was typed and shows the text above the fields as
 * members see it, drawn from the server's marks into markup of the frontend's own, so nothing typed
 * becomes markup (SEC-19). It is a form's own page: a list or a page opens it in a modal.
 */
final readonly class PageForm
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'page';

    /**
     * @param  Factory  $views  Blade.
     * @param  PageAudiences  $audiences  The plans and roles to choose from.
     */
    public function __construct(
        private Factory $views,
        private PageAudiences $audiences,
    ) {}

    /**
     * The form.
     *
     * @param  ?DocumentContent  $page  The page changed, as it stands; null for a new one.
     * @param  PageInput  $input  What the form holds.
     * @param  bool  $preview  Whether to show the text as members see it.
     * @param  ?string  $idempotencyKey  The key the form sends: a new page's, or a change's new version's.
     * @param  ?int  $fromVersion  The version a change's form was drawn from; null for a new page.
     */
    public function draw(?DocumentContent $page, PageInput $input, bool $preview, ?string $idempotencyKey, ?int $fromVersion): Response
    {
        $files = $page === null ? [] : $page->files;
        $fileIds = array_map(static fn (DocumentFile $file): string => $file->id, $files);

        return new Response($this->views->make('admin.pages.form', [
            'page' => $page,
            'input' => $input,
            'choices' => $this->audiences->choices(),
            'preview' => $preview ? PageMarks::blocks($input->body, $fileIds) : null,
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $files), 'file', 'id'),
            'idempotencyKey' => $idempotencyKey,
            'fromVersion' => $fromVersion,
        ])->render());
    }
}
