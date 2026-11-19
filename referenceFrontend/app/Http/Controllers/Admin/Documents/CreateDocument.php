<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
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
 * form is drawn again with what was typed, the text shown as members will see it, and the same key. A
 * refusal goes back to the form in the API's words, with what was typed put back.
 */
final readonly class CreateDocument
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  DocumentForm  $form  The form, drawn again for Preview.
     * @param  UrlGenerator  $urls  The document made and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     */
    public function __construct(
        private ApiClient $api,
        private DocumentForm $form,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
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
            return $this->form->draw(null, $input, true, $key, null);
        }
        $backTo = $this->urls->route('admin.documents.create');
        $document = $input->toCreate();
        if ($document instanceof ShownRefusal) {
            $this->feedback->refused($document, DocumentForm::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $made = $this->api->createDocument($document, $key);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createDocument', DocumentForm::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.documents.show', ['documentId' => $made->id]), 'The document was created.');
    }
}
