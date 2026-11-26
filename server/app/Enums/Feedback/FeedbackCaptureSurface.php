<?php

declare(strict_types=1);

namespace App\Enums\Feedback;

/**
 * What a screenshot or a recording of a feedback report shows (docs/design.md ADM-19), as the browser told
 * the page: the tab alone, a window, or a whole screen.
 */
enum FeedbackCaptureSurface: string
{
    /** The tab the report was sent from. */
    case Browser = 'browser';

    /** A window, which may show more than the page. */
    case Window = 'window';

    /** A whole screen, which may show more than the page. */
    case Monitor = 'monitor';
}
