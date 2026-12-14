<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Certifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Documents\AgreementInput;
use App\Http\Controllers\Admin\Documents\DocumentForm;
use App\Http\Controllers\Admin\Documents\DocumentInput;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/certifications/{certificationId}/documents`: New document's save, a document made for a
 * certification and added last to the documents it carries (docs/design.md CNT-7, PRM-5,
 * createCertificationDocument), with its title, its body and who can read it, and on to the new document's
 * page, where its files are added. It goes with the idempotency key the form carries, so a second press makes
 * no second document, and with no version tag, since it makes a record. Sent with Preview, nothing is made:
 * the new document's page is drawn again with what was typed, the text shown as members will see it, and
 * the same key. A refusal goes back to that page in the API's words, with what was typed put back. Where
 * the Signing card says it must be signed, signing is set once it is made (setDocumentSigning), with the
 * version tag the creation answered; a refusal of that leaves the document made and leads to its page with
 * the refusal and what was typed.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateCertificationDocument
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $pages  The page when the API refuses the certification's read, for Preview.
     * @param  DocumentForm  $form  The form, drawn again for Preview.
     * @param  UrlGenerator  $urls  The document made and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $pages,
        private DocumentForm $form,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it, or preview it.
     *
     * @param  Request  $request  The form, with the fields of {@see DocumentInput} and the idempotency key.
     * @param  string  $certificationId  The certification's id, from the path.
     */
    public function __invoke(Request $request, string $certificationId): Response|RedirectResponse
    {
        $input = DocumentInput::fromRequest($request);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        if (DocumentInput::previewing($request)) {
            // The page drawn again keeps what was typed of Signing as it keeps the rest.
            $this->outcome->typedForThisPage($request);
            $certification = $this->api->readCertification($certificationId);
            if ($certification instanceof Refusal) {
                return $this->pages->refusedPage($certification, 'readCertification', ShowCreateCertificationDocument::TITLE);
            }

            return $this->form->drawNew($input, true, $key, $certification);
        }
        $backTo = $this->urls->route('admin.certifications.documents.create', ['certificationId' => $certificationId]);
        $document = $input->toCertificationDocument();
        if ($document instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $document, DocumentForm::FORM, $backTo);
        }
        $signing = AgreementInput::toSetOnNew($request, true);
        if ($signing instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $signing, DocumentForm::FORM, $backTo);
        }
        $made = $this->api->createCertificationDocument($certificationId, $document, $key);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createCertificationDocument', DocumentForm::FORM, $backTo);
        }

        $page = $this->urls->route('admin.documents.show', ['documentId' => $made->id]);
        $signed = $signing === null ? null : $this->api->setDocumentSigning($made->id, $signing, $made->etag);
        if ($signed instanceof Refusal) {
            // The document stands: its page shows the refusal with what was typed, the key it was made with left behind.
            return $this->outcome->refused($request, $signed, 'setDocumentSigning', DocumentForm::FORM, $page, notKept: [IdempotencyKeys::FIELD]);
        }

        return $this->outcome->to($page);
    }
}
