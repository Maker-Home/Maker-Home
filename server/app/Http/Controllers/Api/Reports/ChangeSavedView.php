<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Reports\ChangeSavedViewRequest;
use App\Http\Resources\Reports\SavedView;
use App\Models\Reports\SavedView as SavedViewRecord;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\SavedViewResources;
use App\Services\Reports\SavedViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change one of the caller's saved views (docs/design.md REP-3): its name, its group, its parameters, its
 * order, or whether it is shared, each checked against its report. Only its maker changes it: a person it
 * is shared with is refused the permission to, and anyone else is answered as for a view that is not
 * there, by the step for records. Its maker changes it only while they may run its report, as saving one
 * asks, so a maker who may no longer open its list changes nothing of a view shared with those who may;
 * they may still remove it. A change takes only what its maker is given (API-26): a parameter on a field they
 * may not see for everyone keeps its value, and one sent anyway, or an order on such a field, is refused.
 */
final readonly class ChangeSavedView
{
    /**
     * @param  SavedViews  $views  The saved views.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  ReportEngine  $engine  Whether the maker may still run the report.
     * @param  SavedViewResources  $resources  The view as the caller is given it.
     */
    public function __construct(
        private SavedViews $views,
        private ReportDefinitions $definitions,
        private ReportEngine $engine,
        private SavedViewResources $resources,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeSavedViewRequest  $request  What changes.
     * @param  SavedViewRecord  $savedViewId  The view the path names.
     * @return SavedView|Refusal `unknownReference` where its report is no longer in the catalogue;
     *                           as running the report; `invalidArgument` for parameters or an order it does not take,
     *                           or one on a field the caller may not see for everyone; or `savedViewNameTaken`.
     */
    public function __invoke(ChangeSavedViewRequest $request, SavedViewRecord $savedViewId): SavedView|Refusal
    {
        $definition = $this->definitions->find($savedViewId->report_key);
        if ($definition === null) {
            return new Refusal(RefusalCode::UnknownReference, 'This view\'s report is no longer offered.', 'The saved view names a report the catalogue no longer holds.');
        }
        $allowed = $this->engine->mayRun(Caller::of($request), $definition);
        if ($allowed !== true) {
            return $allowed;
        }
        $parameters = $this->resources->taken($savedViewId, $definition, $request->parameters(), $request->changesSort(), $request->sort(), Caller::of($request));
        if ($parameters instanceof Refusal) {
            return $parameters;
        }
        $view = $this->views->change($savedViewId, $definition, $request->name(), $request->changesGroup(), $request->groupBy(), $parameters, $request->changesSort(), $request->sort(), $request->shared());

        return $view instanceof Refusal ? $view : $this->resources->one($view, Caller::of($request));
    }
}
