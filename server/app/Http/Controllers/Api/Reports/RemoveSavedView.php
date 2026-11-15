<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\SavedViews;

/**
 * Remove one of the caller's saved views (docs/design.md REP-3). A schedule made from it goes on sending
 * the copy of its parameters and group it holds.
 */
final readonly class RemoveSavedView
{
    /**
     * @param  SavedViews  $views  The saved views.
     */
    public function __construct(private SavedViews $views) {}

    /**
     * Remove it.
     *
     * @param  SavedViewRecord  $savedViewId  The view the path names.
     */
    public function __invoke(SavedViewRecord $savedViewId): null
    {
        $this->views->remove($savedViewId);

        return null;
    }
}
