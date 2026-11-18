<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Pages;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/pages/{pageId}/files/{pageFileId}`: remove a file from a page, from the box on the page
 * that asks first (docs/design.md CNT-3, CNT-4, removeDocumentFile), which makes the page's next version,
 * and go back to the page. Its bytes are not kept, and text that named it shows the mark as typed. A
 * refusal is shown on the page in the API's words.
 */
final readonly class RemovePageFile
{
    /** The form's name on the page. */
    public const string FORM = 'removeFile';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page.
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
     * @param  string  $pageId  The page's id, from the path.
     * @param  string  $pageFileId  The file's id, from the path.
     */
    public function __invoke(Request $request, string $pageId, string $pageFileId): RedirectResponse
    {
        $page = $this->urls->route('admin.pages.show', ['pageId' => $pageId]);
        $removed = $this->api->removeDocumentFile($pageId, $pageFileId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeDocumentFile', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'The file was removed. Its bytes are not kept.');
    }
}
