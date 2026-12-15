<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\Certification;
use App\ApiClient\Document;
use App\ApiClient\DocumentBodyFormat;
use App\ApiClient\DocumentFile;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use App\Support\Portal\VersionBody;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * The pages that write a new document's text and its other fields, and an agreement's next version
 * (docs/design.md CNT-1, CNT-7, AGR-1, AGR-3), each drawn from the field views they share with the
 * document's own page ({@see ShowDocument}): admin.documents.textFields, linkField, audienceFields,
 * menuField, signAgain:
 *
 * - New document, and a certification's New document ({@see self::drawNew()}): the document's own page
 *   (admin.documents.show) drawn with no document, under the record head, with Create. New document asks its
 *   Type first, Text, PDF, drawn disabled since only an agreement can be a PDF ({@see self::PDF_ONLY_AGREEMENT}),
 *   or Link (CNT-7): with Link, the web address in place of the text and Preview. A certification's starts
 *   for the holders of that certification and asks no Type and nothing of the menu, since the server makes
 *   the document not in it. Both ask Signing, as the document's page does, while the Type is Text.
 * - Publish version N of an agreement ({@see self::drawPublish()}, admin.documents.publish): an act's page,
 *   its Type, Text or PDF, its title, its text or its PDF file, and whether everyone signs again and by
 *   which day. Where the agreement is shown is a field of its own page.
 *
 * The text is a text area holding its Markdown, which public/assets/documentEditor.js draws as the rich text
 * editor, offering the document's own files to insert ({@see ShowDocument::editorFiles()}). Drawn after Preview, a
 * page holds what was typed and shows the text over the editor as members see it, drawn by the frontend's
 * reader as the Markdown it will be saved in, so nothing typed becomes markup (SEC-19). A document whose
 * current version was written in the marks or as plain text is loaded as it stands, read as Markdown, and
 * the page says in one line that some of it may now read differently ({@see self::OLDER_FORMAT}); nothing of
 * it is converted. Who can read it is drawn from the plans, roles and certifications to choose from
 * ({@see DocumentAudiences}).
 */
final readonly class DocumentForm
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'document';

    /** The id of the form of a new document's page and of Publish version's, which the head's button sends. */
    public const string FORM_ID = 'documentForm';

    /** What the form says of a document whose current version was written before documents were kept as Markdown. */
    public const string OLDER_FORMAT = 'This text was written in an older format and is now read as Markdown. Check Preview before saving: some of it may read differently.';

    /** The hint beside PDF, drawn disabled, on the Type of a document that need not be signed. */
    public const string PDF_ONLY_AGREEMENT = 'Only an agreement can be a PDF.';

    /** The hint under a document's Description. */
    public const string DESCRIPTION_HINT = 'One line that says what it is for, shown under the title wherever it is listed.';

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
     * @param  CurrentPerson  $access  Whether the person may make a document.
     * @param  UrlGenerator  $urls  Where Back leads.
     * @param  ShowDocument  $page  The document's files as the editor offers them.
     */
    public function __construct(
        private Factory $views,
        private DocumentAudiences $audiences,
        private ClockInterface $clock,
        private OrganizationTime $time,
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private ShowDocument $page,
    ) {}

    /**
     * A new document's page: the document's own page with no document, New document under the record head,
     * Back alone to the list, or for a certification's to the certification by its name, and Create, drawn
     * disabled with the kit's sentence where the person may not make the document; its Signing card open where
     * the person may set signing (setDocumentSigning), which Create sends once the document is made.
     *
     * @param  DocumentInput  $input  What the form holds.
     * @param  bool  $preview  Whether to show the text as members see it; never while Type is Link.
     * @param  ?string  $idempotencyKey  The key the form sends.
     * @param  ?Certification  $certification  The certification a new document is made for (createCertificationDocument); null for any other.
     */
    public function drawNew(DocumentInput $input, bool $preview, ?string $idempotencyKey, ?Certification $certification = null): Response
    {
        $steps = $certification === null
            ? Steps::backAlone($this->urls->route(DocumentsList::ROUTE), 'Documents')
            : Steps::backAlone($this->urls->route('admin.certifications.show', ['certificationId' => $certification->id]), $certification->name);

        return new Response($this->views->make('admin.documents.show', [
            ...$this->fields(null, $input, $preview && $input->bodyType === DocumentInput::TEXT),
            'document' => null,
            'certification' => $certification,
            'steps' => $steps,
            'choices' => $this->audiences->choices(),
            'saveWhyOff' => $this->access->mayCall($certification === null ? 'createDocument' : 'createCertificationDocument') ? null : ($certification === null && $this->access->mayCall('setDocumentSigning') ? ListDocuments::AGREEMENTS_ONLY : NoPermission::WORDS),
            'idempotencyKey' => $idempotencyKey,
            'signingOpen' => $this->access->mayCall('setDocumentSigning'),
        ])->render());
    }

    /**
     * Publish version N of an agreement: an act's page under the record head, Back alone to the document by
     * its title, and its button, Publish version and the number it publishes.
     *
     * @param  Document  $document  The agreement, as it stands.
     * @param  DocumentInput  $input  What the form holds.
     * @param  bool  $preview  Whether to show the text as members see it; never while Type is PDF.
     * @param  ?string  $idempotencyKey  The key the version is published under.
     * @param  string  $etag  The tag of the document the form was drawn with ({@see RecordTags}).
     * @param  array<string, string>  $fromList  The list the document's page was opened from ({@see ShowDocument::fromList()}).
     */
    public function drawPublish(Document $document, DocumentInput $input, bool $preview, ?string $idempotencyKey, string $etag, array $fromList): Response
    {
        return new Response($this->views->make('admin.documents.publish', [
            ...$this->fields($document, $input, $preview && $input->bodyType === DocumentInput::TEXT),
            'document' => $document,
            'steps' => Steps::backAlone($this->urls->route('admin.documents.show', ['documentId' => $document->id, ...$fromList]), $document->title),
            'saveWhyOff' => $document->yours->mayPublish ? null : NoPermission::WORDS,
            'idempotencyKey' => $idempotencyKey,
            'etag' => $etag,
            'fromList' => $fromList,
            'tomorrow' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->time->zone())->modify('+1 day')->format('Y-m-d'),
        ])->render());
    }

    /**
     * What every page that writes a document's text draws its text with ({@see admin.documents.textFields}).
     *
     * @param  ?Document  $document  The document, as it stands; null for a new one.
     * @param  DocumentInput  $input  What the form holds.
     * @param  bool  $preview  Whether to show the text as members see it.
     * @return array{input: DocumentInput, preview: ?VersionBody, files: array<string, DocumentFile>, editorFiles: list<array{id: string, name: string, picture: bool, address: ?string}>, olderFormat: bool}
     */
    private function fields(?Document $document, DocumentInput $input, bool $preview): array
    {
        $files = $document === null ? [] : ($document->files ?? []);
        $fileIds = array_map(static fn (DocumentFile $file): string => $file->id, $files);

        return [
            'input' => $input,
            'preview' => $preview ? VersionBody::of($input->body, self::SAVED_FORMAT, $fileIds) : null,
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $files), 'file', 'id'),
            'editorFiles' => $document === null ? [] : $this->page->editorFiles($document),
            'olderFormat' => $document !== null && $document->linkUrl === null && in_array($document->bodyFormat, [DocumentBodyFormat::Marks, DocumentBodyFormat::Plain], true),
        ];
    }
}
