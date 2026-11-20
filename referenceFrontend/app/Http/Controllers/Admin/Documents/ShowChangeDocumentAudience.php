<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/audience`: the form that changes who can read a document
 * (docs/design.md CNT-1, CNT-7, readDocument), starting from its audience as it stands, with the plans,
 * roles and certifications to choose from ({@see DocumentForm::drawAudience()}). It asks nothing else: the
 * text is published from Edit, and whether it is in the menu is changed on its own card. It carries the
 * document's version tag as this view read it ({@see RecordTags}). A form's own page,
 * which the document's page opens in a modal. It opens only for a person whose role reads every document
 * ({@see AdminAnswers::unlessRoleGives()}).
 */
final readonly class ShowChangeDocumentAudience
{
    /** The page's title. */
    public const string TITLE = 'Who can read it';

    /**
     * @param  ApiClient  $api  The API.
     * @param  DocumentForm  $form  The form.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     */
    public function __construct(
        private ApiClient $api,
        private DocumentForm $form,
        private AdminAnswers $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response
    {
        // The reads answer anyone what they may read, so the screen opens only for a role that reads every document, live now.
        $unopened = $this->pages->unlessRoleGives(PermissionKey::MessagesDocumentViewAll, self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->pages->refusedPage($document, 'readDocument', self::TITLE);
        }

        return $this->form->drawAudience($document, DocumentInput::fromDocument($document), RecordTags::forForm($request, DocumentForm::AUDIENCE_FORM, $document->etag));
    }
}
