<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Feedback;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Middleware\ContentSecurityHeaders;
use Illuminate\Http\Response;

/**
 * `GET /admin/feedback/reports/{feedbackReportId}/{part}`: the screenshot or the recording of a feedback
 * report (docs/design.md ADM-19, readFeedbackReportScreenshot, readFeedbackReportVideo), read with the person's
 * own session, so it is given only to whoever may read reports, and passed on as inert bytes: of the type the
 * server kept it as where that is one a report takes, never sniffed as another, under a policy that loads
 * nothing and runs nothing, never stored along the way. The report's page shows the picture and plays the
 * recording from here. A refusal, a file gone or of any other type is not found.
 */
final readonly class ShowFeedbackFile
{
    /** The types a report's files are kept as. */
    private const array TYPES = ['image/png', 'image/jpeg', 'image/webp', 'video/webm', 'video/mp4'];

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The file.
     *
     * @param  string  $feedbackReportId  The report's id, from the path.
     * @param  string  $part  `screenshot` or `video`, from the path.
     */
    public function __invoke(string $feedbackReportId, string $part): Response
    {
        $file = $part === 'video' ? $this->api->readFeedbackReportVideo($feedbackReportId) : $this->api->readFeedbackReportScreenshot($feedbackReportId);
        $type = $file instanceof Refusal ? null : strtolower(trim(explode(';', $file->mediaType)[0]));
        if ($file instanceof Refusal || ! in_array($type, self::TYPES, true)) {
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }

        return new Response($file->bytes, 200, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            ContentSecurityHeaders::HEADER => ContentSecurityHeaders::FILE_POLICY,
            'Cache-Control' => 'no-store',
        ]);
    }
}
