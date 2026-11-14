<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\SavedViews;
use App\Support\Refusal;

/**
 * Remove one of the caller's saved views (docs/design.md REP-3). A view a schedule sends stays until the
 * schedule is removed.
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
     * @return Refusal|null Nothing; `stillDependedOn` while a schedule sends it.
     */
    public function __invoke(SavedViewRecord $savedViewId): ?Refusal
    {
        $removed = $this->views->remove($savedViewId);

        return $removed === true ? null : $removed;
    }
}
