<?php

/*
 * The admin screens for scheduled jobs and the job queue (OPS-12, `docs/reference/architecture.md`): the
 * schedule, the jobs that can be scheduled and the form for one, the runs, the queue, and the three
 * things done from them. Under /admin, behind the sign-in door; the menu entry and the actions are
 * App\Providers\AdminJobsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Jobs\ListJobQueueItems;
use App\Http\Controllers\Admin\Jobs\ListSchedulableJobs;
use App\Http\Controllers\Admin\Jobs\ListScheduledJobRuns;
use App\Http\Controllers\Admin\Jobs\ListScheduledJobs;
use App\Http\Controllers\Admin\Jobs\RemoveScheduledJob;
use App\Http\Controllers\Admin\Jobs\RetryJobQueueItem;
use App\Http\Controllers\Admin\Jobs\ScheduleJob;
use App\Http\Controllers\Admin\Jobs\ShowScheduleForm;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/jobs')->middleware(RequireSignIn::ALIAS)->name('admin.jobs')->group(function (): void {
    $id = Ids::PATTERN;
    $job = '[A-Za-z0-9._:-]{1,200}';
    Route::get('/', ListScheduledJobs::class);
    Route::get('/schedulable', ListSchedulableJobs::class)->name('.schedulable');
    Route::get('/schedulable/{job}', ShowScheduleForm::class)->where('job', $job)->name('.schedule');
    Route::post('/schedulable/{job}', ScheduleJob::class)->where('job', $job)->name('.scheduleJob');
    Route::get('/runs', ListScheduledJobRuns::class)->name('.runs');
    Route::get('/queue', ListJobQueueItems::class)->name('.queue');
    Route::post('/queue/{jobQueueItemId}/retry', RetryJobQueueItem::class)->where('jobQueueItemId', $id)->name('.retry');
    Route::post('/{scheduledJobId}/remove', RemoveScheduledJob::class)->where('scheduledJobId', $id)->name('.remove');
});
