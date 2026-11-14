<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reports;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Reports\CreateSavedViewRequest;
use App\Http\Resources\Reports\SavedView;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\SavedViews;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Save a view of a report (docs/design.md REP-3): a named set of its own parameters, with the column its
 * rows are grouped by, kept for the caller alone. A view is saved only of a report the caller may run.
 */
final readonly class CreateSavedView
{
    /**
     * @param  SavedViews  $views  The saved views.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  ReportEngine  $engine  Whether the caller may run the report.
     */
    public function __construct(
        private SavedViews $views,
        private ReportDefinitions $definitions,
        private ReportEngine $engine,
    ) {}

    /**
     * Save it.
     *
     * @param  CreateSavedViewRequest  $request  The report, the name and the parameters.
     * @return SavedView|Refusal `unknownReference` for a report the catalogue does not hold; as running
     *                           the report; `malformed` for parameters it does not take; or
     *                           `savedViewNameTaken`.
     */
    public function __invoke(CreateSavedViewRequest $request): SavedView|Refusal
    {
        $caller = Caller::of($request);
        $definition = $this->definitions->find($request->reportKey());
        $person = $this->views->personOf($caller);
        if ($definition === null || $person === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no such report.', 'reportKey names no report of the catalogue.', ['reportKey' => 'Not found.']);
        }
        $allowed = $this->engine->mayRun($caller, $definition);
        if ($allowed !== true) {
            return $allowed;
        }
        $view = $this->views->create($person, $definition, $request->name(), $request->groupBy(), $request->parameters() ?? []);

        return $view instanceof Refusal ? $view : SavedView::of($view);
    }
}
