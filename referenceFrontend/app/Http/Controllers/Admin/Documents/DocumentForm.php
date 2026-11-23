<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\Certification;
use App\ApiClient\Document;
use App\ApiClient\DocumentBodyFormat;
use App\ApiClient\DocumentFile;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Portal\VersionBody;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * The document's form (docs/design.md CNT-1, CNT-7, AGR-1), drawn for a new document or for its one Edit.
 * The form that writes a text is a page of its own at the full width, never a modal, since writing needs
 * the width and Escape must not lose it: the title; the text, a text area that holds its Markdown, which
 * public/assets/documentEditor.js draws as the rich text editor with its own switch to the Markdown and
 * back, offering the document's own files to insert ({@see self::editorFiles()}); one line under it that
 * Preview shows the document as members will read it; the document's files with the mark of each; who can
 * read it ({@see DocumentAudiences}) and whether it is shown in the menu; Preview; Save and Cancel. Drawn
 * after Preview, it holds what was typed and shows the text above the fields as members see it, drawn by
 * the frontend's reader as the Markdown it will be saved in, so nothing typed becomes markup (SEC-19). A
 * document whose current version was written in the marks or as plain text is loaded as it stands, read
 * as Markdown, and the form says in one line that some of it may now read differently ({@see
 * self::OLDER_FORMAT}); nothing of it is converted.
 *
 * Edit asks its Type first, Text or PDF (AGR-1): with PDF, a PDF file in place of the text, and no
 * Preview; only an agreement can be a PDF, so on any other document PDF is drawn disabled and why. An
 * agreement is read by everyone, so its group Who can read it is drawn disabled with the words that say
 * so, and the menu's tick is drawn disabled where the person's roles do not manage the document
 * ({@see DocumentScreen::managesIt()}). The form for a new document asks its Type too, Text, PDF, drawn
 * disabled with the same words, or Link (CNT-7): with Link, the web address in place of the text, its
 * files and Preview. A document that is a link keeps the short form, opened in a modal: its title, its
 * web address, who can read it and the menu's tick, with no Type, since a link stays a link. A new
 * document of a certification is drawn on the same page from the certification's page, its audience
 * starting at the holders of that certification, and asks nothing of the menu, since it is made not in
 * it. After a later call of Edit's save was refused, the form says what was saved ({@see SeveralCallSave}).
 */
final readonly class DocumentForm
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'document';

    /** What the form says of a document whose current version was written before documents were kept as Markdown. */
    public const string OLDER_FORMAT = 'This text was written in an older format and is now read as Markdown. Check Preview before saving: some of it may read differently.';

    /** The hint beside PDF, drawn disabled, on Edit's Type of a document that need not be signed. */
    public const string PDF_ONLY_AGREEMENT = 'Only an agreement can be a PDF.';

    /** The most bytes a PDF version may have, the API's own limit (the server's DocumentVersionPdfs::MAX_BYTES). */
    public const int PDF_MOST_BYTES = 5_000_000;

    /**
     * The format the server keeps a new version of a document's text in, the API's `bodyFormat`, which
     * Preview draws the text in, so that it shows what will be saved: Markdown, whatever format the
     * document's version stands in now.
     */
    public const DocumentBodyFormat SAVED_FORMAT = DocumentBodyFormat::Markdown;

    /**
     * @param  Factory  $views  Blade.
     * @param  DocumentAudiences  $audiences  The plans, roles and certifications to choose from.
     * @param  ClockInterface  $clock  Now, for the first day an agreement's day to sign again by may be.
     * @param  OrganizationTime  $time  The organization's time zone, whose days those are.
     * @param  DocumentScreen  $screen  Whether the person's roles manage the document, which its menu's tick asks.
     * @param  AdminFeedback  $feedback  What was saved before a later call was refused.
     * @param  UrlGenerator  $urls  The address on the frontend each of the document's pictures is drawn from.
     */
    public function __construct(
        private Factory $views,
        private DocumentAudiences $audiences,
        private ClockInterface $clock,
        private OrganizationTime $time,
        private DocumentScreen $screen,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * The form.
     *
     * @param  ?Document  $document  The document edited, as it stands; null for a new one.
     * @param  DocumentInput  $input  What the form holds.
     * @param  bool  $preview  Whether to show the text as members see it; never while Type is PDF or Link, nor for a link.
     * @param  ?string  $idempotencyKey  The key the form sends: a new document's, or its new version's.
     * @param  ?string  $etag  The tag of the document an edit's form was drawn with ({@see RecordTags}); null for a new document.
     * @param  ?Certification  $certification  The certification a new document is made for (createCertificationDocument); null for any other.
     */
    public function draw(?Document $document, DocumentInput $input, bool $preview, ?string $idempotencyKey, ?string $etag, ?Certification $certification = null): Response
    {
        $files = $document === null ? [] : ($document->files ?? []);
        $fileIds = array_map(static fn (DocumentFile $file): string => $file->id, $files);
        $link = $document?->linkAddress !== null;

        return new Response($this->views->make('admin.documents.form', [
            'document' => $document,
            'certification' => $certification,
            'input' => $input,
            'choices' => $document === null || $document->signing === null ? $this->audiences->choices() : null,
            'preview' => $preview && $input->bodyType === DocumentInput::TEXT && ! $link ? VersionBody::of($input->body, self::SAVED_FORMAT, $fileIds) : null,
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $files), 'file', 'id'),
            'editorFiles' => $document === null ? [] : $this->editorFiles($document->id, $files),
            'olderFormat' => $document !== null && ! $link && in_array($document->bodyFormat, [DocumentBodyFormat::Marks, DocumentBodyFormat::Plain], true),
            'managesIt' => $document === null || $this->screen->managesIt($document),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'idempotencyKey' => $idempotencyKey,
            'etag' => $etag,
            'tomorrow' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->time->zone())->modify('+1 day')->format('Y-m-d'),
        ])->render());
    }

    /**
     * The document's files as the editor offers them to insert: each its id, its name, whether it is a
     * picture, and for a picture the path on the frontend it is drawn from, which the editor draws it from
     * and from nowhere else.
     *
     * @param  string  $documentId  The document.
     * @param  list<DocumentFile>  $files  Its files.
     * @return list<array{id: string, name: string, picture: bool, address: ?string}>
     */
    private function editorFiles(string $documentId, array $files): array
    {
        return array_map(fn (DocumentFile $file): array => [
            'id' => $file->id,
            'name' => $file->name,
            'picture' => DocumentWords::isPicture($file->type),
            'address' => DocumentWords::isPicture($file->type) ? $this->urls->route('admin.documents.file', ['documentId' => $documentId, 'fileId' => $file->id], false) : null,
        ], $files);
    }
}
