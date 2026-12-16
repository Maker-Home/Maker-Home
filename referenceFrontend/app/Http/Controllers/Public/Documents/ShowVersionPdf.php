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
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /documents/{documentId}/versions/{versionNumber}/pdf`: the PDF of a version given as one
 * (docs/design.md AGR-1, AGR-2, SEC-17, SEC-19, `readDocumentVersionPdf`), one call, made with the
 * signed-in person's session where there is one and with none otherwise, so it is given to whoever may
 * read the version and to nobody else.
 *
 * Its bytes are given as an attachment that no shared cache keeps (`private`, kept by the browser, which
 * asks again before using it), so the device's own viewer opens
 * it and no browser draws it as a page of the frontend: of type PDF where the API says it is one and as
 * bytes alone otherwise, with the API's disposition where that is an attachment and a plain attachment
 * otherwise, never sniffed, and under a policy that loads nothing and runs nothing
 * ({@see ContentSecurityHeaders::FILE_POLICY}), so a browser that opens it in place anyway holds it in an
 * opaque origin with no script. A refusal is drawn as a page in the API's words, with its status, in the
 * page shell as a kiosk, with no menu and no link but Back to the page the person came from where the
 * Referer names a page of this frontend (its path alone, never its query), so a person at a check-in
 * tablet cannot leave the signing from it; as a public page it carries its own address as its canonical and a
 * sentence of description (POR-24).
 */
final readonly class ShowVersionPdf
{
    /** The page's title where the API refuses. */
    public const string TITLE = 'Agreement';

    /** The page's sentence for search engines where the API refuses. */
    public const string DESCRIPTION = 'The PDF of a version of a document.';

    /** The type a PDF is given as. */
    public const string PDF = 'application/pdf';

    /** The type anything else is given as. */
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
     */
    public function __invoke(Request $request, string $documentId, string $versionNumber): Response
    {
        $file = $this->api->readDocumentVersionPdf($documentId, $versionNumber);
        if ($file instanceof Refusal) {
            $shown = $this->refusals->forPerson($file, 'readDocumentVersionPdf');

            return new Response($this->views->make('public.documents.refused', ['title' => self::TITLE, 'canonical' => $request->url(), 'description' => self::DESCRIPTION, 'refusal' => $shown, 'back' => RefererPage::path($request)])->render(), AdminResponses::statusOf($shown));
        }
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return new Response($file->bytes, 200, [
            'Content-Type' => $type === self::PDF ? self::PDF : self::BYTES,
            'Content-Disposition' => preg_match('/^attachment\s*(;|$)/i', $file->disposition) === 1 ? $file->disposition : 'attachment',
            'X-Content-Type-Options' => 'nosniff',
            ContentSecurityHeaders::HEADER => ContentSecurityHeaders::FILE_POLICY,
            'Cache-Control' => MarkCacheControl::PRIVATE,
        ]);
    }
}
