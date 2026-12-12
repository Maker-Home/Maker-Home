<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use Illuminate\Http\Response;

/**
 * `GET /admin/violations/{violationId}/files/{violationFileId}`: a file of a violation, read from the
 * violation's card Files (docs/design.md VIO-2, VIO-7, readViolationFile), one call. Its bytes are given as the
 * API gave them, as an attachment that is not kept along the way and is never shown as a page: a PDF, a JPEG, a
 * PNG or a WebP keeps its type, and anything else is given as bytes alone, which a browser only saves. A file
 * the admin may not have is refused in the API's words.
 */
final readonly class DownloadViolationFile
{
    /** The types a file keeps. */
    public const array TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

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
     * The file.
     *
     * @param  string  $violationId  The violation's id, from the path.
     * @param  string  $violationFileId  The file's id, from the path.
     */
    public function __invoke(string $violationId, string $violationFileId): Response
    {
        $file = $this->api->readViolationFile($violationId, $violationFileId);
        if ($file instanceof Refusal) {
            return $this->pages->refusedPage($file, 'readViolationFile', 'File');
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
