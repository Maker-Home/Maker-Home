<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\Certification;
use App\ApiClient\Document;
use App\ApiClient\DocumentBodyFormat;
use App\ApiClient\DocumentFile;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\RecordTags;
use App\Support\Portal\VersionBody;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * The document forms (docs/design.md CNT-1, CNT-7), each a form's own page that the list or a document's
 * page opens in a modal. The text form is drawn for a new document or for Edit: the title and the text,
 * with the marks it may use listed under it; a new document also asks who can read it, with the plans,
 * roles and certifications to choose from ({@see DocumentAudiences}), and whether it is shown in the menu,
 * and a document edited lists its files, each with the mark that puts it in the text. Drawn after Preview,
 * it holds what was typed and shows the text above the fields as members see it, drawn from the server's
 * marks into markup of the frontend's own, so nothing typed becomes markup (SEC-19). For an agreement, a
 * document that must be signed, the text form publishes its next version (AGR-1, AGR-3): it asks as well
 * whether everyone must sign again and by which day, tomorrow or later in the organization's time zone.
 * Edit asks first its Type, Text or PDF (AGR-1): with PDF, a PDF file in place of the text and its marks,
 * and no Preview; only an agreement can be a PDF, so on any other document PDF is drawn disabled and why.
 * The form for a new document asks no Type.
 * A new document of a certification is drawn on the same form from the certification's page, its audience
 * starting at the holders of that certification, and asks nothing of the menu, since it is made not in it.
 * The audience form, for Change, asks who can read the document and nothing else.
 */
final readonly class DocumentForm
{
    /** The text form's name on its page, as its refusal names it. */
    public const string FORM = 'document';

    /** What the body's hint adds where an agreement's version before was kept as plain text, since its next one is drawn with the marks. */
    public const string FROM_PLAIN = 'The earlier versions were plain text. This one is drawn with formatting, so check the preview before publishing.';

    /** The hint beside PDF, drawn disabled, on Edit's Type of a document that need not be signed. */
    public const string PDF_ONLY_AGREEMENT = 'Only an agreement can be a PDF.';

    /** The most bytes a PDF version may have, the API's own limit (the server's DocumentVersionPdfs::MAX_BYTES). */
    public const int PDF_MOST_BYTES = 5_000_000;

    /**
     * The format the server keeps a new version of a document's text in, the API's `bodyFormat`, which
     * Preview draws the text in, so that it shows what will be saved: the marks, until the server keeps a
     * new version in Markdown, `markdown` ({@see VersionBody::MARKDOWN}). A document whose version stands
     * in Markdown is previewed in Markdown whatever this says, since the server never keeps a version of
     * it in the marks again.
     */
    public const DocumentBodyFormat|string SAVED_FORMAT = DocumentBodyFormat::Marks;

    /** The audience form's name on its page, as its refusal names it. */
    public const string AUDIENCE_FORM = 'documentAudience';

    /**
     * @param  Factory  $views  Blade.
     * @param  DocumentAudiences  $audiences  The plans, roles and certifications to choose from.
     * @param  ClockInterface  $clock  Now, for the first day an agreement's day to sign again by may be.
     * @param  OrganizationTime  $time  The organization's time zone, whose days those are.
     */
    public function __construct(
        private Factory $views,
        private DocumentAudiences $audiences,
        private ClockInterface $clock,
        private OrganizationTime $time,
    ) {}

    /**
     * The text form.
     *
     * @param  ?Document  $document  The document edited, as it stands; null for a new one.
     * @param  DocumentInput  $input  What the form holds.
     * @param  bool  $preview  Whether to show the text as members see it; never while Type is PDF.
     * @param  ?string  $idempotencyKey  The key the form sends: a new document's, or its new version's.
     * @param  ?string  $etag  The tag of the document an edit's form was drawn with ({@see RecordTags}); null for a new document.
     * @param  ?Certification  $certification  The certification a new document is made for (createCertificationDocument); null for any other.
     */
    public function draw(?Document $document, DocumentInput $input, bool $preview, ?string $idempotencyKey, ?string $etag, ?Certification $certification = null): Response
    {
        $files = $document === null ? [] : ($document->files ?? []);
        $fileIds = array_map(static fn (DocumentFile $file): string => $file->id, $files);

        return new Response($this->views->make('admin.documents.form', [
            'document' => $document,
            'certification' => $certification,
            'input' => $input,
            'choices' => $document === null ? $this->audiences->choices() : null,
            'preview' => $preview && $input->bodyType === DocumentInput::TEXT ? VersionBody::of($input->body, self::previewFormat($document), $fileIds) : null,
            'files' => array_column(array_map(static fn (DocumentFile $file): array => ['id' => $file->id, 'file' => $file], $files), 'file', 'id'),
            'idempotencyKey' => $idempotencyKey,
            'etag' => $etag,
            'tomorrow' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->time->zone())->modify('+1 day')->format('Y-m-d'),
        ])->render());
    }

    /**
     * The format Preview draws the text in: Markdown where the document's version already stands in it,
     * and otherwise the format the server keeps a new version in.
     *
     * @param  ?Document  $document  The document edited, as it stands; null for a new one.
     */
    private static function previewFormat(?Document $document): DocumentBodyFormat|string
    {
        $format = $document?->bodyFormat;

        return ($format instanceof DocumentBodyFormat ? $format->value : $format) === VersionBody::MARKDOWN ? VersionBody::MARKDOWN : self::SAVED_FORMAT;
    }

    /**
     * The audience form.
     *
     * @param  Document  $document  The document, as it stands.
     * @param  DocumentInput  $input  What the form holds: the audience it starts from.
     * @param  string  $etag  The tag of the document the form carries ({@see RecordTags}).
     */
    public function drawAudience(Document $document, DocumentInput $input, string $etag): Response
    {
        return new Response($this->views->make('admin.documents.audience', [
            'document' => $document,
            'input' => $input,
            'etag' => $etag,
            'choices' => $this->audiences->choices(),
        ])->render());
    }
}
