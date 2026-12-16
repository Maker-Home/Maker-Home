<?php

/*
 * The admin's feedback reports (docs/design.md ADM-19): the menu's way in, which opens the list on the new
 * reports, the list, a report's page with its screenshot and
 * recording, closing a report as done or declined, reopening it, and deleting it.
 * App\Providers\AdminFeedbackServiceProvider adds the list to the menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Feedback\CloseFeedbackReport;
use App\Http\Controllers\Admin\Feedback\DeleteFeedbackReport;
use App\Http\Controllers\Admin\Feedback\ListFeedback;
use App\Http\Controllers\Admin\Feedback\OpenFeedback;
use App\Http\Controllers\Admin\Feedback\ReopenFeedbackReport;
use App\Http\Controllers\Admin\Feedback\ShowFeedbackFile;
use App\Http\Controllers\Admin\Feedback\ShowFeedbackReport;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function () use ($id): void {
    Route::get('/feedback', OpenFeedback::class)->name('feedback.index');
    Route::get('/feedback/reports', ListFeedback::class)->name('feedback.list');
    Route::get('/feedback/reports/{feedbackReportId}', ShowFeedbackReport::class)->where('feedbackReportId', $id)->name('feedback.show');
    Route::get('/feedback/reports/{feedbackReportId}/{part}', ShowFeedbackFile::class)->where(['feedbackReportId' => $id, 'part' => 'screenshot|video'])->name('feedback.file');
    Route::post('/feedback/reports/{feedbackReportId}/close', CloseFeedbackReport::class)->where('feedbackReportId', $id)->name('feedback.close');
    Route::post('/feedback/reports/{feedbackReportId}/reopen', ReopenFeedbackReport::class)->where('feedbackReportId', $id)->name('feedback.reopen');
    Route::delete('/feedback/reports/{feedbackReportId}', DeleteFeedbackReport::class)->where('feedbackReportId', $id)->name('feedback.delete');
});
