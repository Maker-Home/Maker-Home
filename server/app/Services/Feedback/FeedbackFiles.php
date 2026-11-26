<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Files\StoredFileType;
use App\Models\Feedback\FeedbackReport;
use App\Support\Files\FilePurpose;

/**
 * The two purposes a feedback report keeps files for (docs/design.md ADM-19, CNT-3): its screenshot and
 * its recording, each kept encrypted, since a screen may show any person's details, and reached only
 * through the report by a caller who may read it. A screenshot is a PNG, JPEG or WebP picture of at most
 * five megabytes and 8,192 pixels on a side; a recording is a WebM or MP4 video of at most twelve megabytes.
 * Each type is decided from the file's bytes.
 */
final class FeedbackFiles
{
    /** The purpose a report's screenshot is kept for. */
    public const string SCREENSHOT = 'feedbackScreenshot';

    /** The purpose a report's recording is kept for. */
    public const string VIDEO = 'feedbackVideo';

    /** The largest screenshot taken: five megabytes. */
    public const int SCREENSHOT_MAX_BYTES = 5 * 1024 * 1024;

    /** The widest and the tallest screenshot taken, in pixels. */
    public const int SCREENSHOT_MAX_PIXELS = 8_192;

    /** The largest recording taken: twelve megabytes. */
    public const int VIDEO_MAX_BYTES = 12 * 1024 * 1024;

    /**
     * The purpose of a report's screenshot.
     */
    public static function screenshot(): FilePurpose
    {
        return new FilePurpose(self::SCREENSHOT, FeedbackReport::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], self::SCREENSHOT_MAX_BYTES, true, VisibilityClass::Name);
    }

    /**
     * The purpose of a report's recording.
     */
    public static function video(): FilePurpose
    {
        return new FilePurpose(self::VIDEO, FeedbackReport::class, [StoredFileType::Webm, StoredFileType::Mp4], self::VIDEO_MAX_BYTES, true, VisibilityClass::Name);
    }
}
