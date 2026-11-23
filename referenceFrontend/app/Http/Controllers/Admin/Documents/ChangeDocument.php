<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeDocumentRequest;
use App\ApiClient\Document;
use App\ApiClient\Omitted;
use App\ApiClient\PublishDocumentVersionRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUpload;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `PATCH /admin/documents/{documentId}`: the save of a document's one Edit (docs/design.md CNT-1, CNT-4,
 * CNT-7, API-26), and back to its page. The document is read first (readDocument), and each part of what
 * was typed is sent only where it differs from the document as it stands; a form sent with nothing changed
 * calls nothing. Its calls go in this one order, each with the version tag the call before it answered,
 * the first with the tag the form was drawn with ({@see SeveralCallSave}):
 *
 * 1. Its title and text, published as its next version (publishDocumentVersion), with the idempotency key
 *    the form carries, so a second press publishes no second version. The text is the Markdown the editor
 *    wrote into the text area, or what was typed there with script off, its line ends sent as line feeds.
 * 2. Who can read it and whether it is in the menu (changeDocument), one call with each only where it
 *    changed, which writes no version. Who can read it is read only where the form drew it to choose (never
 *    on an agreement, which is read by everyone), and the menu's tick only for a person whose roles manage
 *    the document ({@see DocumentScreen::managesIt()}): a group posted anyway is not read, and one posted
 *    without its field is not sent, never read as cleared. A plan, a role or a certification chosen with
 *    none named is refused before anything is sent.
 *
 * A refusal with nothing saved yet comes back to the form in the server's words, with what was typed put
 * back, the text among it, and the tag it was sent with ({@see RecordTags}): after "someone changed this
 * since you opened it" the writer opens the current version from the link the form draws. A refusal of
 * the second call after the version was saved comes back with the refusal at its field and the line that
 * says what was saved ({@see SeveralCallSave::refusedAfterSaving()}), with what was typed, so the text is
 * never lost, and with a new idempotency key, since the version published took the one sent. Sent with
 * Preview, nothing is changed: the form is drawn again with what was typed, the tag it was drawn with and
 * the text shown as members will see it, and the menu's tick, where it was drawn disabled and so not sent,
 * as the document has it.
 *
 * The text is compared with the document's as the form sent it: the editor sends a text nobody changed
 * exactly as it was loaded, so a save of who can read it or of the menu alone publishes no version. A
 * text put back after a refusal is compared with the document as it stands, never with itself.
 *
 * For an agreement, a document that must be signed (AGR-1, AGR-3), the version takes effect at once. Where
 * the form's tick asks everyone to sign again, the day it gives is sent as `signAgainBy`, and everyone who
 * signed an earlier version must sign this one by then; unticked, nothing more is sent and they stay
 * current, and a tick with no day sends nothing and is answered on the day's field
 * ({@see AgreementInput::signAgainBy()}). The sentence it closes with says which.
 *
 * With Type PDF (AGR-1), the version is given as a PDF in place of the text: the file chosen is read once
 * ({@see FileUploads::read()}), encoded in base64 once and sent in the one publish, with the title, the day
 * to sign again by, the key and the tag. No file, one that did not arrive, or one over
 * {@see DocumentForm::PDF_MOST_BYTES} sends nothing and is answered on the field. A version answered at the
 * number the document stood at, the same PDF and title, changed nothing. The file is never kept: after any
 * refusal the form comes back without it, to be chosen again. Preview with PDF shows no preview.
 *
 * A document that is a link stays one (CNT-7): its version is its title and its web address alone, and a
 * Type sent with it is not read.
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
     * @param  AdminFeedback  $feedback  A fault of the form found here, and the refusal of a later call.
     * @param  FileUploads  $uploads  The PDF file, as it arrived.
     * @param  DocumentScreen  $screen  Whether the person's roles manage the document, which its menu's tick asks.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private DocumentForm $form,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private FileUploads $uploads,
        private DocumentScreen $screen,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send it, or preview it.
     *
     * @param  Request  $request  The form, with the title, the Type and the text or the PDF file, who can read it, the menu's tick, the tag it was drawn with and the idempotency key; for an agreement, whether everyone signs again, and by which day.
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
            // A tick drawn disabled is not sent, so it is drawn again as the document has it.
            $shown = $request->exists(DocumentInput::IN_MENU) && $this->screen->managesIt($document) ? $input : $input->withInMenu($document->inMenu);

            return $this->form->draw($document, $shown, true, $key, $etag);
        }
        $signAgainBy = $document->signing === null ? null : AgreementInput::signAgainBy($request);
        if ($signAgainBy instanceof ShownRefusal) {
            return $this->unsendable($request, $signAgainBy, $backTo);
        }
        $pdf = $input->bodyType === DocumentInput::PDF && $document->linkAddress === null;
        $version = $pdf ? $this->pdfVersion($input, $this->uploads->read($file, self::CHOOSE_PDF), $signAgainBy) : $input->toVersion($document, $signAgainBy);
        if ($version instanceof ShownRefusal) {
            return $this->unsendable($request, $version, $backTo);
        }
        $change = $this->changeOf($request, $document, $input);
        if ($change instanceof ShownRefusal) {
            return $this->unsendable($request, $change, $backTo);
        }
        $shown = $this->urls->route('admin.documents.show', ['documentId' => $documentId]);
        if ($version === null && $change === null) {
            return $this->outcome->done($request, $shown, 'Nothing was changed.');
        }
        $save = new SeveralCallSave($etag, ($version === null ? 0 : 1) + ($change === null ? 0 : 1));
        $published = null;
        if ($version !== null) {
            $refused = $save->call(function (string $tag) use ($documentId, $version, $key, &$published): Refusal|string {
                $published = $this->api->publishDocumentVersion($documentId, $version, $key, $tag);

                return $published instanceof Refusal ? $published : $published->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'publishDocumentVersion', $backTo);
            }
        }
        if ($change !== null) {
            $refused = $save->call(function (string $tag) use ($documentId, $change): Refusal|string {
                $changed = $this->api->changeDocument($documentId, $change, $tag);

                return $changed instanceof Refusal ? $changed : $changed->etag;
            });
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'changeDocument', $backTo);
            }
        }

        return $this->outcome->done($request, $shown, $this->doneWords($document, $published, $pdf, $signAgainBy, $change !== null));
    }

    /**
     * The change of who can read the document and whether it is in the menu, as changeDocument takes it,
     * each only where the form drew it for this person, sent it, and it differs from the document as it
     * stands.
     *
     * @param  Request  $request  The form.
     * @param  Document  $document  The document as it stands.
     * @param  DocumentInput  $input  What the form holds.
     * @return ChangeDocumentRequest|ShownRefusal|null Null where neither changed; `malformed`, on the plan,
     *                                                 the role or the certification, for one of them chosen
     *                                                 with none named.
     */
    private function changeOf(Request $request, Document $document, DocumentInput $input): ChangeDocumentRequest|ShownRefusal|null
    {
        $audience = $document->signing === null && $request->exists(DocumentInput::AUDIENCE) ? $input->toAudience($document) : null;
        if ($audience instanceof ShownRefusal) {
            return $audience;
        }
        $inMenu = $request->exists(DocumentInput::IN_MENU) && $this->screen->managesIt($document) && $input->inMenu !== $document->inMenu;
        if ($audience === null && ! $inMenu) {
            return null;
        }

        return new ChangeDocumentRequest(audience: $audience === null ? Omitted::Field : $audience->audience, inMenu: $inMenu ? $input->inMenu : Omitted::Field);
    }

    /**
     * What the save closes with: the version published, for an agreement with whether everyone signs it
     * again; that the document was saved, where only who can read it or the menu changed; that nothing was
     * changed, where a PDF and a title the same as the document's were answered at the version it stood at.
     *
     * @param  Document  $document  The document as it stood.
     * @param  Document|Refusal|null  $published  The publish's answer; null where no version was sent.
     * @param  bool  $pdf  Whether the version was given as a PDF.
     * @param  ?string  $signAgainBy  The day everyone who signed an earlier version must sign it by; null for none.
     * @param  bool  $changed  Whether who can read it or the menu was changed.
     */
    private function doneWords(Document $document, Document|Refusal|null $published, bool $pdf, ?string $signAgainBy, bool $changed): string
    {
        if (! $published instanceof Document || ($pdf && $published->version === $document->version)) {
            return $changed ? 'The document was saved.' : 'Nothing was changed.';
        }
        if ($document->signing !== null) {
            return 'Version '.$published->version.' of '.$published->title.' is published. Everyone who signed an earlier version '
                .($signAgainBy === null ? 'stays current.' : 'must sign it by '.MembershipWords::day($signAgainBy).'.');
        }

        return 'The document was saved as version '.$published->version.'.';
    }

    /**
     * Where what was typed cannot be sent: back to the form with it, the refusal at its field, nothing sent.
     *
     * @param  Request  $request  The form's request.
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  string  $backTo  The form's page.
     */
    private function unsendable(Request $request, ShownRefusal $refusal, string $backTo): RedirectResponse
    {
        $this->feedback->refused($refusal, DocumentForm::FORM);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * Where a call is refused: back to the form, with the line that says what was saved where the version
     * was saved before ({@see SeveralCallSave::refusedAfterSaving()}), without the idempotency key the
     * version took, so the form draws a new one; otherwise as any refusal, with what was typed and the tag
     * it was sent with.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $backTo  The form's page.
     */
    private function refused(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $backTo): RedirectResponse
    {
        if ($save->saved()) {
            // The key went with the version, which is published: the next change of the text is a new sending, under a new key.
            $request->request->remove(IdempotencyKeys::FIELD);
        }

        return $save->refusedAfterSaving($request, $this->feedback, $this->refusals->forPerson($refused, $operation), DocumentForm::FORM, $backTo)
            ?? $this->outcome->refused($request, $refused, $operation, DocumentForm::FORM, $backTo);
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
