<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Document;
use App\ApiClient\PublishDocumentVersionRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUpload;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/documents/{documentId}/versions`: Publish version N of an agreement (docs/design.md AGR-1,
 * AGR-3, CNT-4, API-26), from its page ({@see ShowPublishDocumentVersion}), and on to the document's page,
 * keeping the list it was opened from. The document is read first (readDocument). It makes one call, with
 * the tag the page was drawn with: the version (publishDocumentVersion), with the idempotency key the form
 * carries, so a second press publishes no second version. It takes effect at once. Where the form's tick asks everyone to sign again,
 * the day it gives is sent as `signAgainBy`, and everyone who signed an earlier version must sign this one
 * by then; unticked, nothing more is sent and they stay current, and a tick with no day sends nothing and
 * is answered on the day's field ({@see AgreementInput::signAgainBy()}). With Type Text, the title and the
 * text, sent only where either differs from the agreement's. With Type PDF, the file chosen in place of
 * the text, read once ({@see FileUploads::read()}), encoded in base64 once and sent in the one publish;
 * no file, one that did not arrive, or one over {@see DocumentForm::PDF_MOST_BYTES} sends nothing and is
 * answered on the field. A version answered at the number the document stood at, the same PDF and title,
 * changed nothing. The file is never kept: after any refusal the page comes back without it.
 *
 * A refusal comes back to the page in the server's words, with what was typed put back and the tag it was
 * sent with. Sent with Preview, nothing is published: the page is drawn again with what was typed and the
 * text as members will see it, every field typed put back, whether everyone signs again and by which day
 * among them ({@see ShowPublishDocumentVersion::PREVIEWED}); the file is never put back. Where the agreement is shown is a field of its own page ({@see ChangeDocument}). A document
 * that is no agreement publishes nothing here, and goes back to its page. The sentence the save closes with
 * says which version was published, and whether everyone signs it again.
 */
final readonly class PublishDocumentVersion
{
    /** What a person reads where no PDF file was chosen, or the one chosen did not arrive. */
    private const string CHOOSE_PDF = 'Choose a PDF file.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The document's page and Publish version's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  FileUploads  $uploads  The PDF file, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private FileUploads $uploads,
    ) {}

    /**
     * Publish it, or preview it.
     *
     * @param  Request  $request  The form, with the Type, the title and the text or the PDF file, whether everyone signs again and by which day, the menu's tick, the tag it was drawn with and the idempotency key.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): RedirectResponse
    {
        // The file is taken out of the request before anything reads the request whole, so that nothing which puts the form back after a refusal keeps it.
        $file = $request->files->get(DocumentInput::PDF);
        $request->files->remove(DocumentInput::PDF);
        $from = ShowDocument::fromList($request);
        $backTo = $this->urls->route('admin.documents.versions.create', ['documentId' => $documentId, ...$from]);
        $shown = $this->urls->route('admin.documents.show', ['documentId' => $documentId, ...$from]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'publishDocumentVersion', DocumentForm::FORM, $backTo);
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->outcome->refused($request, $document, 'readDocument', DocumentForm::FORM, $backTo);
        }
        if ($document->signing === null) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        $input = DocumentInput::fromRequest($request);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        if (DocumentInput::previewing($request)) {
            // Every field typed comes back, the tick to sign again and its day among them; the file is never kept.
            $this->outcome->keep(ShowPublishDocumentVersion::PREVIEWED, ['shown' => '1']);

            return $this->outcome->shownAgain($request, DocumentForm::FORM, $backTo);
        }
        $signAgainBy = AgreementInput::signAgainBy($request);
        if ($signAgainBy instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $signAgainBy, DocumentForm::FORM, $backTo);
        }
        $pdf = $input->bodyType === DocumentInput::PDF;
        $version = $pdf ? $this->pdfVersion($input, $this->uploads->read($file, self::CHOOSE_PDF), $signAgainBy) : $input->toVersion($document, $signAgainBy);
        if ($version instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $version, DocumentForm::FORM, $backTo);
        }
        if ($version === null) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        $published = $this->api->publishDocumentVersion($documentId, $version, $key, $etag);
        if ($published instanceof Refusal) {
            return $this->outcome->refused($request, $published, 'publishDocumentVersion', DocumentForm::FORM, $backTo);
        }

        return $this->outcome->done($request, $shown, $this->doneWords($document, $published, $pdf, $signAgainBy));
    }

    /**
     * What the publish closes with: the version published, with whether everyone signs it again; that nothing
     * was changed, where a PDF and a title the same as the agreement's were answered at the version it stood at.
     *
     * @param  Document  $document  The agreement as it stood.
     * @param  Document  $published  The publish's answer.
     * @param  bool  $pdf  Whether the version was given as a PDF.
     * @param  ?string  $signAgainBy  The day everyone who signed an earlier version must sign it by; null for none.
     */
    private function doneWords(Document $document, Document $published, bool $pdf, ?string $signAgainBy): string
    {
        if ($pdf && $published->version === $document->version) {
            return 'Nothing was changed.';
        }

        return 'Version '.$published->version.' of '.$published->title.' is published. Everyone who signed an earlier version '
            .($signAgainBy === null ? 'stays current.' : 'must sign it by '.MembershipWords::day($signAgainBy).'.');
    }

    /**
     * The version given as the PDF file chosen, read once: held to the API's limit, and encoded once.
     *
     * @param  DocumentInput  $input  What the form holds: the title.
     * @param  FileUpload  $upload  The PDF file, as it arrived.
     * @param  ?string  $signAgainBy  The day everyone who signed an earlier version must sign it by; null for none.
     * @return PublishDocumentVersionRequest|ShownRefusal `malformed`, on the PDF file, where none was chosen,
     *                                                    it did not arrive, or it is over the limit.
     */
    private function pdfVersion(DocumentInput $input, FileUpload $upload, ?string $signAgainBy): PublishDocumentVersionRequest|ShownRefusal
    {
        if ($upload->fault !== null) {
            return new ShownRefusal(RefusalCode::Malformed->value, self::CHOOSE_PDF, [DocumentInput::PDF => self::CHOOSE_PDF]);
        }
        if (strlen($upload->bytes) > DocumentForm::PDF_MOST_BYTES) {
            $tooLarge = 'A PDF can be at most 5 MB.';

            return new ShownRefusal(RefusalCode::Malformed->value, $tooLarge, [DocumentInput::PDF => $tooLarge]);
        }

        return $input->toPdfVersion($upload->bytes, $signAgainBy);
    }
}
