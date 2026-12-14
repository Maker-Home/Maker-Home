<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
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
 * `POST /admin/documents`: create a document from its form (docs/design.md CNT-1, CNT-4, CNT-7,
 * createDocument), as its first version, with who can read it and whether it is shown in the menu, and go
 * to its page, where its files are added. The form carries the idempotency key its page drew, so a second
 * press creates no second document (API-4). Sent with Preview, nothing is created: the
 * new document's page is drawn again with what was typed, the text shown as members will see it over the
 * editor, and the same key. A refusal goes back to the new document's page in the API's words, with what
 * was typed put back and the head marked as holding changes. Where the Signing card of a text says it must be
 * signed, signing is set once it is made (setDocumentSigning, AGR-4), with the version tag the creation
 * answered; a refusal of that leaves the document made and leads to its page, which shows the refusal at
 * its Signing card as it shows one of its Save, with what was typed.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateDocument
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  DocumentForm  $form  The form, drawn again for Preview.
     * @param  UrlGenerator  $urls  The document made and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private DocumentForm $form,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it, or preview it.
     *
     * @param  Request  $request  The form, with the fields of {@see DocumentInput} and the idempotency key.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $input = DocumentInput::fromRequest($request);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        if (DocumentInput::previewing($request)) {
            // The page drawn again keeps what was typed of Signing as it keeps the rest.
            $this->outcome->typedForThisPage($request);

            return $this->form->drawNew($input, true, $key);
        }
        $backTo = $this->urls->route('admin.documents.create');
        $document = $input->toCreate();
        if ($document instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $document, DocumentForm::FORM, $backTo);
        }
        $signing = AgreementInput::toSetOnNew($request, $input->bodyType === DocumentInput::TEXT);
        if ($signing instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $signing, DocumentForm::FORM, $backTo);
        }
        $made = $this->api->createDocument($document, $key);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createDocument', DocumentForm::FORM, $backTo);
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
