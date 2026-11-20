<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/documents/{documentId}/signing`: Stop requiring signing, from the Signing card, behind
 * the box that asks first (docs/design.md CNT-7, AGR-1, clearDocumentSigning): the document is no longer an
 * agreement, and nothing anyone signed is changed. Back to the document's page, whose cards it redraws
 * ({@see ShowDocument::SIGNING}). A document someone has signed is not changed, and that refusal, as any,
 * is shown in the Signing card in the API's words. It goes with the document's version tag the box was
 * drawn with ({@see RecordTags}).
 */
final readonly class ClearDocumentSigning
{
    /** The form's name on the page, as its refusal names it. */
    public const string FORM = 'documentSigningClear';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The document's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form, with the tag it was drawn with.
     * @param  string  $documentId  The document's id, from the path.
     */
    public function __invoke(Request $request, string $documentId): RedirectResponse
    {
        $shown = $this->urls->route('admin.documents.show', ['documentId' => $documentId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'clearDocumentSigning', self::FORM, $shown);
        }
        $cleared = $this->api->clearDocumentSigning($documentId, $etag);
        if ($cleared instanceof Refusal) {
            return $this->outcome->refused($request, $cleared, 'clearDocumentSigning', self::FORM, $shown);
        }

        return $this->outcome->done($request, $shown, $cleared->title.' no longer needs to be signed.');
    }
}
