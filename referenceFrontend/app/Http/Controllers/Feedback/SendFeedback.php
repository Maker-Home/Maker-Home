<?php

declare(strict_types=1);

namespace App\Http\Controllers\Feedback;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SendFeedbackReportRequest;
use App\Enums\PageReason;
use App\Support\Admin\AnswersWith;
use App\Support\Feedback\FeedbackAnswer;
use App\Support\Kit\FileUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `POST /feedback`: the endpoint the Feedback widget sends its report to (docs/design.md ADM-19). It takes the
 * widget's one multipart request, `report` and an optional `screenshot` and `video`, and passes it on to the
 * server's `sendFeedbackReport` as the person signed in through this browser, the report's text as it came
 * and each file's bytes as they came; it judges none of them, so the server alone decides what a report is
 * and which files it takes. It answers as the widget's protocol says ({@see FeedbackAnswer}). A part it does
 * not know is ignored, and a file that did not arrive whole is answered as too large. The forgery check of every form of the frontend stands in front of it, and the
 * widget sends the form's secret with the report.
 */
#[AnswersWith(PageReason::ScriptCall)]
final readonly class SendFeedback
{
    /** The parts of the request that hold a file, as the protocol names them. */
    private const array FILES = ['screenshot', 'video'];

    /**
     * @param  ApiClient  $api  The API, as the person signed in.
     * @param  FileUploads  $uploads  Reads each file sent.
     */
    public function __construct(private ApiClient $api, private FileUploads $uploads) {}

    /**
     * Pass it on.
     *
     * @param  Request  $request  The widget's request.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $report = $request->request->get('report');
        if (! is_string($report) || $report === '') {
            return FeedbackAnswer::refusal(400, 'invalid', 'The report could not be read. Reload the page and send it again.', 'report');
        }
        $files = [];
        foreach (self::FILES as $part) {
            $upload = $this->uploads->read($request->files->get($part), '');
            if (! $upload->chosen) {
                continue;
            }
            if ($upload->fault !== null) {
                return FeedbackAnswer::refusal(413, 'tooLarge', $upload->fault, $part);
            }
            $files[$part] = base64_encode($upload->bytes);
        }
        $stored = $this->api->sendFeedbackReport(new SendFeedbackReportRequest($report, $files['screenshot'] ?? Omitted::Field, $files['video'] ?? Omitted::Field));

        return $stored instanceof Refusal ? FeedbackAnswer::refused($stored) : FeedbackAnswer::stored($stored);
    }
}
