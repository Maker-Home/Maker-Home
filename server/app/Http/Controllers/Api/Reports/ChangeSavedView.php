<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Reports\ChangeSavedViewRequest;
use App\Http\Resources\Reports\SavedView;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\SavedViews;
use App\Support\Refusal;

/**
 * Change one of the caller's saved views (docs/design.md REP-3): its name, its group or its parameters,
 * each checked against its report.
 */
final readonly class ChangeSavedView
{
    /**
     * @param  SavedViews  $views  The saved views.
     * @param  ReportDefinitions  $definitions  The catalogue.
     */
    public function __construct(
        private SavedViews $views,
        private ReportDefinitions $definitions,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeSavedViewRequest  $request  What changes.
     * @param  SavedViewRecord  $savedViewId  The view the path names.
     * @return SavedView|Refusal `unknownReference` where its report is no longer in the catalogue;
     *                           `malformed` for parameters it does not take; or `savedViewNameTaken`.
     */
    public function __invoke(ChangeSavedViewRequest $request, SavedViewRecord $savedViewId): SavedView|Refusal
    {
        $definition = $this->definitions->find($savedViewId->report_key);
        if ($definition === null) {
            return new Refusal(RefusalCode::UnknownReference, 'This view\'s report is no longer offered.', 'The saved view names a report the catalogue no longer holds.');
        }
        $view = $this->views->change($savedViewId, $definition, $request->name(), $request->changesGroup(), $request->groupBy(), $request->parameters());

        return $view instanceof Refusal ? $view : SavedView::of($view);
    }
}
