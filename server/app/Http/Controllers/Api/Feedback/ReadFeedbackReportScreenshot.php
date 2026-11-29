<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Feedback;

use App\Models\Feedback\FeedbackReport;
use App\Services\Feedback\FeedbackFiles;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read the screenshot of a feedback report (docs/design.md ADM-19, CNT-3): its bytes, of the type they were kept
 * as, never to be guessed as another, under a policy that runs nothing, as an attachment that must not be
 * stored along the way. The admin's page of the report shows it. It is reached only through the report, by a
 * caller who may read reports, and is given to every such caller with nothing asked of the report's sender.
 */
final readonly class ReadFeedbackReportScreenshot
{
    /**
     * @param  StoredFiles  $files  Gives the file.
     */
    public function __construct(private StoredFiles $files) {}

    /**
     * The screenshot.
     *
     * @param  FeedbackReport  $feedbackReportId  The report the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a report with no screenshot, one
     *                                    never sent or deleted since it was closed; `unavailable` when the
     *                                    file cannot be given now.
     */
    public function __invoke(FeedbackReport $feedbackReportId): StoredFileDownload|Refusal
    {
        $file = $this->files->of(FeedbackFiles::SCREENSHOT, $feedbackReportId)[0] ?? null;
        $download = $file === null ? StandardRefusals::notFound() : $this->files->download(FeedbackFiles::SCREENSHOT, $feedbackReportId, $file->public_id, 'screenshot');

        // The permission to view feedback reports gives a report whole: its file names no person, so nothing of the sender is asked.
        return $download instanceof Refusal ? $download : new StoredFileDownload($download->file, $download->name);
    }
}
