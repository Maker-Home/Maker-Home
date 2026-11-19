<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\Document;
use App\ApiClient\DocumentFile;
use App\Support\Portal\DocumentMarks;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The document forms (docs/design.md CNT-1, CNT-7), each a form's own page that the list or a document's
 * page opens in a modal. The text form is drawn for a new document or for Edit: the title and the text,
 * with the marks it may use listed under it; a new document also asks who can read it, with the plans,
 * roles and certifications to choose from ({@see DocumentAudiences}), and whether it is shown in the menu,
 * and a document edited lists its files, each with the mark that puts it in the text. Drawn after Preview,
 * it holds what was typed and shows the text above the fields as members see it, drawn from the server's
 * marks into markup of the frontend's own, so nothing typed becomes markup (SEC-19). The audience form,
 * for Change, asks who can read the document and nothing else.
 */
final readonly class DocumentForm
{
    /** The text form's name on its page, as its refusal names it. */
    public const string FORM = 'document';

    /** The audience form's name on its page, as its refusal names it. */
    public const string AUDIENCE_FORM = 'documentAudience';

    /**
     * @param  Factory  $views  Blade.
     * @param  DocumentAudiences  $audiences  The plans, roles and certifications to choose from.
     */
    public function __construct(
        private Factory $views,
        private DocumentAudiences $audiences,
    ) {}

    /**
     * The text form.
     *
     * @param  ?Document  $document  The document edited, as it stands; null for a new one.
     * @param  DocumentInput  $input  What the form holds.
     * @param  bool  $preview  Whether to show the text as members see it.
     * @param  ?string  $idempotencyKey  The key the form sends: a new document's, or its new version's.
     * @param  ?int  $fromVersion  The version an edit's form was drawn from; null for a new document.
     */
    public function draw(?Document $document, DocumentInput $input, bool $preview, ?string $idempotencyKey, ?int $fromVersion): Response
    {
        $files = $document === null ? [] : ($document->files ?? []);
        $fileIds = array_map(static fn (DocumentFile $file): string => $file->id, $files);

        return new Response($this->views->make('admin.documents.form', [
            'document' => $document,
            'input' => $input,
            'choices' => $document === null ? $this->audiences->choices() : null,
            'preview' => $preview ? DocumentMarks::blocks($input->body, $fileIds) : null,
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $files), 'file', 'id'),
            'idempotencyKey' => $idempotencyKey,
            'fromVersion' => $fromVersion,
        ])->render());
    }

    /**
     * The audience form.
     *
     * @param  Document  $document  The document, as it stands.
     * @param  DocumentInput  $input  What the form holds: the audience it starts from.
     */
    public function drawAudience(Document $document, DocumentInput $input): Response
    {
        return new Response($this->views->make('admin.documents.audience', [
            'document' => $document,
            'input' => $input,
            'choices' => $this->audiences->choices(),
        ])->render());
    }
}
