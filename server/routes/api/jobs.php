<?php

/*
 * The operations of the jobs tag (docs/design.md OPS-12, section 5.5): the jobs that can be scheduled,
 * the scheduled jobs and their runs, and the items of the job queue. Loaded under /api/v1 in the api
 * group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Jobs\ListJobQueueItems;
use App\Http\Controllers\Api\Jobs\ListSchedulableJobs;
use App\Http\Controllers\Api\Jobs\ListScheduledJobRuns;
use App\Http\Controllers\Api\Jobs\ListScheduledJobs;
use App\Http\Controllers\Api\Jobs\RemoveScheduledJob;
use App\Http\Controllers\Api\Jobs\RetryJobQueueItem;
use App\Http\Controllers\Api\Jobs\ScheduleJob;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/schedulableJobs', [ListSchedulableJobs::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/scheduledJobs', [ListScheduledJobs::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/scheduledJobs', [ScheduleJob::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobSchedule),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotSchedulable, RefusalCode::Unavailable),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/scheduledJobs/{scheduledJobId}', [RemoveScheduledJob::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobSchedule),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('scheduledJobId'),
]);
Route::get('/scheduledJobRuns', [ListScheduledJobRuns::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/jobQueueItems', [ListJobQueueItems::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/jobQueueItems/{jobQueueItemId}/retries', [RetryJobQueueItem::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobRetry),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotFailed, RefusalCode::NotRunnable),
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
