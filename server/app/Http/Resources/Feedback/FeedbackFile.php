<?php

declare(strict_types=1);

namespace App\Http\Resources\Feedback;

use App\Enums\Feedback\FeedbackCaptureSurface;
use App\Support\Contract\Example;

/**
 * The screenshot or the recording of a feedback report (ADM-19): its type and size as the
 * server kept it, and what the page said of it. Its bytes are read with the report's own operation for it.
 */
#[Example(['mediaType' => 'image/png', 'sizeBytes' => 183402, 'durationMs' => null, 'surface' => 'browser'])]
final readonly class FeedbackFile
{
    /**
     * @param  string  $mediaType  Its media type, as its bytes decided it.
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  ?FeedbackSize  $size  Its width and height in pixels, as the page said; null where it did not.
     * @param  ?int  $durationMs  How long a recording runs, in milliseconds, as the page said; null for a screenshot, or where it did not.
     * @param  ?FeedbackCaptureSurface  $surface  What it shows, as the browser told the page; null where it did not.
     */
    public function __construct(
        public string $mediaType,
        public int $sizeBytes,
        public ?FeedbackSize $size,
        public ?int $durationMs,
        public ?FeedbackCaptureSurface $surface,
    ) {}
}
