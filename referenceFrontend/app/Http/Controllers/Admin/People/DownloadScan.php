<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/agreement-signatures/{agreementSignatureId}/scan`: the scan of an agreement
 * signed on paper, downloaded from the Agreements card of the person's page (docs/design.md AGR-7,
 * readSignatureScan), one call. The API records each reading. Its bytes are given as the API gave them,
 * as an attachment that is not kept along the way and is never shown as a page: a PDF, a JPEG or a PNG
 * keeps its type, and anything else is given as bytes alone, which a browser only saves. A scan the admin
 * may not have is refused in the API's words.
 */
final readonly class DownloadScan
{
    /** The types a scan keeps. */
    public const array TYPES = ['application/pdf', 'image/jpeg', 'image/png'];

    /** The type anything else is given as. */
    public const string BYTES = 'application/octet-stream';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $pages  The page for a refusal.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $pages,
    ) {}

    /**
     * The scan.
     *
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $agreementSignatureId  The signature's id, from the path.
     */
    public function __invoke(string $personId, string $agreementSignatureId): Response
    {
        $file = $this->api->readSignatureScan($agreementSignatureId);
        if ($file instanceof Refusal) {
            return $this->pages->refusedPage($file, 'readSignatureScan', 'Scan');
        }
        $type = strtolower(trim(explode(';', $file->mediaType)[0]));

        return new Response($file->bytes, 200, [
            'Content-Type' => in_array($type, self::TYPES, true) ? $type : self::BYTES,
            'Content-Disposition' => str_starts_with(strtolower($file->disposition), 'attachment') ? $file->disposition : 'attachment',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
