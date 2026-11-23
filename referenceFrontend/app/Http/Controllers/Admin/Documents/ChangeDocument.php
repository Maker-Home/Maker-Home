<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\PublishDocumentVersionRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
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
use Illuminate\Http\Response;

/**
 * `PATCH /admin/documents/{documentId}`: Edit's save, a document's title and text published as its next
 * version (docs/design.md CNT-1, CNT-4, CNT-7, API-26, publishDocumentVersion), and back to its page. The
 * document is read first (readDocument), so that a title and a text that are the document's as it stands
 * send nothing. The version goes with the document's version tag the form was drawn with
 * ({@see RecordTags}) and the idempotency key the form carries, so a version someone else published
 * meanwhile is refused in the API's words and nothing is overwritten, and a second press publishes no
 * second version. Who can read it and whether it is in the menu are not on this form: each is changed on
 * its own card ({@see ChangeDocumentAudience}, {@see ChangeDocumentMenu}). Sent with Preview, nothing is
 * changed: the form is drawn again with what was typed, the tag it was drawn with and the text shown as
 * members will see it, the document's files among it. A refusal goes back to the form in the API's words,
 * with what was typed put back.
 *
 * For an agreement, a document that must be signed (AGR-1, AGR-3), the save publishes its next version,
 * which takes effect at once. Where the form's tick asks everyone to sign again, the day it gives is sent
 * as `signAgainBy`, and everyone who signed an earlier version must sign this one by then; unticked,
 * nothing more is sent and they stay current, and a tick with no day sends nothing and is answered on the
 * day's field ({@see AgreementInput::signAgainBy()}). The sentence it closes with says which.
 *
 * With Type PDF (AGR-1), the version is given as a PDF in place of the text: the file chosen is read once
 * ({@see FileUploads::read()}), encoded in base64 once and sent in the one publish, with the title, the day
 * to sign again by, the key and the tag. No file, one that did not arrive, or one over
 * {@see DocumentForm::PDF_MOST_BYTES} sends nothing and is answered on the field. A version answered at the
 * number the document stood at, the same PDF and title, says nothing was changed. The file is never kept:
 * after any refusal the form comes back without it, to be chosen again. Preview with PDF shows no preview.
 *
 * A document that is a link stays one (CNT-7): its save publishes its title and its web address alone, and
 * a Type sent with it is not read.
 */
final readonly class ChangeDocument
{
    /** What a person reads where no PDF file was chosen, or the one chosen did not arrive. */
    private const string CHOOSE_PDF = 'Choose a PDF file.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  DocumentForm  $form  The form, drawn again for Preview.
     * @param  UrlGenerator  $urls  The document's page and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A day to sign again by, or a PDF file, refused here.
     * @param  FileUploads  $uploads  The PDF file, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private DocumentForm $form,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it, or preview it.
     *
     * @param  Request  $request  The form, with the title, the Type and the text or the PDF file, the tag it was drawn with and the idempotency key; for an agreement, whether everyone signs again, and by which day.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response|RedirectResponse
    {
        // The file is taken out of the request before anything reads the request whole, so that nothing which puts the form back after a refusal keeps it.
        $file = $request->files->get(DocumentInput::PDF);
        $request->files->remove(DocumentInput::PDF);
        $backTo = $this->urls->route('admin.documents.edit', ['documentId' => $documentId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'publishDocumentVersion', DocumentForm::FORM, $backTo);
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->outcome->refused($request, $document, 'readDocument', DocumentForm::FORM, $backTo);
        }
        $input = DocumentInput::fromRequest($request);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        if (DocumentInput::previewing($request)) {
            return $this->form->draw($document, $input, true, $key, $etag);
        }
        $signAgainBy = $document->signing === null ? null : AgreementInput::signAgainBy($request);
        if ($signAgainBy instanceof ShownRefusal) {
            $this->feedback->refused($signAgainBy, DocumentForm::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $shown = $this->urls->route('admin.documents.show', ['documentId' => $documentId]);
        $version = $input->bodyType === DocumentInput::PDF && $document->linkAddress === null ? $this->pdfVersion($input, $this->uploads->read($file, self::CHOOSE_PDF), $signAgainBy) : $input->toVersion($document, $signAgainBy);
        if ($version instanceof ShownRefusal) {
            $this->feedback->refused($version, DocumentForm::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        if ($version === null) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        $published = $this->api->publishDocumentVersion($documentId, $version, $key, $etag);
        if ($published instanceof Refusal) {
            return $this->outcome->refused($request, $published, 'publishDocumentVersion', DocumentForm::FORM, $backTo);
        }
        if ($input->bodyType === DocumentInput::PDF && $published->version === $document->version) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        if ($document->signing !== null) {
            return $this->outcome->done($request, $shown, 'Version '.$published->version.' of '.$published->title.' is published. Everyone who signed an earlier version '
                .($signAgainBy === null ? 'stays current.' : 'must sign it by '.MembershipWords::day($signAgainBy).'.'));
        }

        return $this->outcome->done($request, $shown, 'The document was saved as version '.$published->version.'.');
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
