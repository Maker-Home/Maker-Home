<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Feedback;

use Illuminate\Http\RedirectResponse;

/**
 * `GET /admin/feedback`: the menu's way in to the feedback reports (docs/design.md ADM-19), which opens the
 * list on its view New ({@see FeedbackList::newView()}), so a person sees first what waits for them. Clear all
 * on the list shows every report.
 */
final readonly class OpenFeedback
{
    /**
     * @param  FeedbackList  $reports  The list, whose view New it opens.
     */
    public function __construct(private FeedbackList $reports) {}

    /**
     * On to the list.
     */
    public function __invoke(): RedirectResponse
    {
        return new RedirectResponse($this->reports->newAddress(), 303);
    }
}
