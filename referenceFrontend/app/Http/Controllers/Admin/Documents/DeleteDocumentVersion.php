<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/documents/{documentId}/versions/{versionNumber}`: delete a version nobody has signed and that is
 * not current, from the box on the document's page that asks first (docs/design.md AGR-1, deleteDocumentVersion),
 * and go back to the page, where the versions are drawn again without it and nothing is said. A refusal is shown
 * in the versions card in the API's words.
 */
final readonly class DeleteDocumentVersion
{
    /** The form's name on the page. */
    public const string FORM = 'deleteVersion';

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
     * @param  Request  $request  The form's request.
     * @param  string  $documentId  The document's id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     */
    public function __invoke(Request $request, string $documentId, string $versionNumber): RedirectResponse
    {
        $page = $this->urls->route('admin.documents.show', ['documentId' => $documentId, ...ShowDocument::fromList($request)]);
        $deleted = $this->api->deleteDocumentVersion($documentId, $versionNumber);
        if ($deleted instanceof Refusal) {
            return $this->outcome->refused($request, $deleted, 'deleteDocumentVersion', self::FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowDocument::VERSIONS);
    }
}
