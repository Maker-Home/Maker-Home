<?php

/*
 * The admin screens for reports (docs/design.md REP-1 to REP-9, ADM-1): the catalogue; a report's page,
 * for a run of it, for one of the caller's saved views of it and for a run asked from a view; running and
 * exporting, from the page or from an admin list; saving, updating and deleting a view; and the schedules, made and deleted. The forms that
 * save and update a view and the new schedule's form are pages of their own, which the pages open in a
 * modal. App\Providers\AdminReportsServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Reports\ChangeSavedView;
use App\Http\Controllers\Admin\Reports\CreateReportSchedule;
use App\Http\Controllers\Admin\Reports\CreateSavedView;
use App\Http\Controllers\Admin\Reports\ExportListReport;
use App\Http\Controllers\Admin\Reports\ExportReportRun;
use App\Http\Controllers\Admin\Reports\ListReports;
use App\Http\Controllers\Admin\Reports\ListReportSchedules;
use App\Http\Controllers\Admin\Reports\RemoveReportSchedule;
use App\Http\Controllers\Admin\Reports\RemoveSavedView;
use App\Http\Controllers\Admin\Reports\RunReport;
use App\Http\Controllers\Admin\Reports\ShowChangeSavedView;
use App\Http\Controllers\Admin\Reports\ShowCreateReportSchedule;
use App\Http\Controllers\Admin\Reports\ShowReport;
use App\Http\Controllers\Admin\Reports\ShowSavedViews;
use App\Http\Controllers\Admin\Reports\ShowSaveView;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';
$key = '[A-Za-z][A-Za-z0-9]{0,63}';

Route::prefix('admin/reports')->middleware(RequireSignIn::ALIAS)->name('admin.reports.')->group(function () use ($id, $key): void {
    Route::get('/', ListReports::class)->name('index');
    Route::get('/{reportKey}', ShowReport::class)->where('reportKey', $key)->name('show');
    Route::post('/{reportKey}/export', ExportListReport::class)->where('reportKey', $key)->name('lists.export');
    Route::post('/{reportKey}/runs', RunReport::class)->where('reportKey', $key)->name('runs.store');
    Route::get('/{reportKey}/runs/{reportRunId}', ShowReport::class)->where(['reportKey' => $key, 'reportRunId' => $id])->name('run');
    Route::post('/{reportKey}/runs/{reportRunId}/export', ExportReportRun::class)->where(['reportKey' => $key, 'reportRunId' => $id])->name('runs.export');
    Route::get('/{reportKey}/savedViews', ShowSavedViews::class)->where('reportKey', $key)->name('views.index');
    Route::get('/{reportKey}/savedViews/new', ShowSaveView::class)->where('reportKey', $key)->name('views.create');
    Route::post('/{reportKey}/savedViews', CreateSavedView::class)->where('reportKey', $key)->name('views.store');
    Route::get('/{reportKey}/savedViews/{savedViewId}', ShowReport::class)->where(['reportKey' => $key, 'savedViewId' => $id])->name('view');
    Route::get('/{reportKey}/savedViews/{savedViewId}/runs/{reportRunId}', ShowReport::class)->where(['reportKey' => $key, 'savedViewId' => $id, 'reportRunId' => $id])->name('viewRun');
    Route::get('/{reportKey}/savedViews/{savedViewId}/edit', ShowChangeSavedView::class)->where(['reportKey' => $key, 'savedViewId' => $id])->name('views.edit');
    Route::patch('/{reportKey}/savedViews/{savedViewId}', ChangeSavedView::class)->where(['reportKey' => $key, 'savedViewId' => $id])->name('views.change');
    Route::delete('/{reportKey}/savedViews/{savedViewId}', RemoveSavedView::class)->where(['reportKey' => $key, 'savedViewId' => $id])->name('views.remove');
});

Route::prefix('admin/reportSchedules')->middleware(RequireSignIn::ALIAS)->name('admin.reports.schedules.')->group(function () use ($id): void {
    Route::get('/', ListReportSchedules::class)->name('index');
    Route::get('/new', ShowCreateReportSchedule::class)->name('create');
    Route::post('/', CreateReportSchedule::class)->name('store');
    Route::delete('/{reportScheduleId}', RemoveReportSchedule::class)->where('reportScheduleId', $id)->name('remove');
});
