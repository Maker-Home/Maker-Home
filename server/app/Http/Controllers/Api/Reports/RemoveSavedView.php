<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\SavedViews;

/**
 * Remove one of the caller's saved views (docs/design.md REP-3). Only its maker removes it: a person it
 * is shared with is refused the permission to, and anyone else is answered as for a view that is not
 * there, by the step for records. A schedule made from it goes on sending the copy of its parameters,
 * group and order it holds.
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
