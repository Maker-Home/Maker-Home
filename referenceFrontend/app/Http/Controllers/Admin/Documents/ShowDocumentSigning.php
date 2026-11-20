<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/documents/{documentId}/signing`: Require signing and Change signing, the one form that makes
 * a document one that must be signed, an agreement, or changes its terms (docs/design.md CNT-7, AGR-1,
 * AGR-3, MEM-4, setDocumentSigning): whether it holds a membership until it is signed, which starts as the
 * document says now and unticked for one not signed, and whether signatures expire, which starts as it
 * says now and with "no" chosen for one not signed. It carries the document's version tag as this view
 * read it ({@see RecordTags}), so signing is turned on only over the document the admin read. The Signing card of the
 * document's page opens it in a modal, and it is a page of its own with script off.
 */
final readonly class ShowDocumentSigning
{
    /** The page's title where the API refuses it. */
    public const string TITLE = 'Signing';

    /**
     * @param  ApiClient  $api  The API.
     * @param  DocumentScreen  $screen  Whether the screen opens for the person.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private DocumentScreen $screen,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): Response
    {
        $unopened = $this->screen->unopened(self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $document = $this->api->readDocument($documentId);
        if ($document instanceof Refusal) {
            return $this->pages->refusedPage($document, 'readDocument', self::TITLE);
        }

        return new Response($this->views->make('admin.documents.signing', ['document' => $document, 'etag' => RecordTags::forForm($request, SetDocumentSigning::FORM, $document->etag)])->render());
    }
}
