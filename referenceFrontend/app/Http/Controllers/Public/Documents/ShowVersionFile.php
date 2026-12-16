<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Documents;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Http\Middleware\MarkCacheControl;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RefererPage;
use App\Support\Portal\PictureData;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /documents/{documentId}/versions/{versionNumber}/files/{fileId}`: a file as a version of a document held it
 * (docs/design.md CNT-4, CNT-7, SEC-19, SEC-62, `readDocumentVersionFile`), one call, made with the signed-in
 * person's session where there is one and with none otherwise, as the version's PDF is ({@see ShowVersionPdf}),
 * so it is given to whoever may read the version, its signer among them, and to nobody else.
 *
 * Its bytes are given as an attachment that no shared cache keeps (`private`, kept by the browser, which asks
 * again before using it): a picture keeps its type, so the version's text can draw it, and any other file is
 * given as bytes alone, which a browser only saves, never sniffed, and under a policy that loads nothing and runs
 * nothing ({@see ContentSecurityHeaders::FILE_POLICY}). A refusal is drawn as a page in the API's words, with its
 * status, in the page shell as a kiosk, with no link but Back to the page the person came from, its own address
 * as its canonical and a sentence of description (POR-24).
 */
final readonly class ShowVersionFile
{
    /** The page's title where the API refuses. */
    public const string TITLE = 'File';

    /** The page's sentence for search engines where the API refuses. */
    public const string DESCRIPTION = 'A file a version of a document holds.';

    /** The type a file that is not a picture is given as. */
    public const string BYTES = 'application/octet-stream';

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  The API's refusal in a person's words.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The file, or the page that says why it cannot be had.
     *
     * @param  Request  $request  The request, whose Referer names the page the person came from.
     * @param  string  $documentId  The document's id, from the path.
     * @param  string  $versionNumber  The version's number, from the path.
     * @param  string  $fileId  The file's id, from the path.
     */
    public function __invoke(Request $request, string $documentId, string $versionNumber, string $fileId): Response
    {
        $file = $this->api->readDocumentVersionFile($documentId, $versionNumber, $fileId);
        if ($file instanceof Refusal) {
            $shown = $this->refusals->forPerson($file, 'readDocumentVersionFile');

            return new Response($this->views->make('public.documents.refused', ['title' => self::TITLE, 'canonical' => $request->url(), 'description' => self::DESCRIPTION, 'refusal' => $shown, 'back' => RefererPage::path($request)])->render(), AdminResponses::statusOf($shown));
        }
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return new Response($file->bytes, 200, [
            'Content-Type' => in_array($type, PictureData::PICTURES, true) ? $type : self::BYTES,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'X-Content-Type-Options' => 'nosniff',
            ContentSecurityHeaders::HEADER => ContentSecurityHeaders::FILE_POLICY,
            'Cache-Control' => MarkCacheControl::PRIVATE,
        ]);
    }
}
