<?php

/*
 * The operations of the jobs tag (OPS-12, `docs/reference/architecture.md`): the jobs that can be
 * scheduled, the scheduled jobs and their runs, and the items of the job queue.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Jobs\ListSchedulableJobs;
use App\Http\Controllers\Api\Jobs\ListScheduledJobRuns;
use App\Http\Controllers\Api\Jobs\ListScheduledJobs;
use App\Http\Controllers\Api\Jobs\RemoveScheduledJob;
use App\Http\Controllers\Api\Jobs\ScheduleJob;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/schedulableJobs', [ListSchedulableJobs::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'scheduledJob'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/scheduledJobs', [ListScheduledJobs::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/scheduledJobs', [ScheduleJob::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotSchedulable, RefusalCode::Unavailable),
    SetResponseStatus::using(201),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/scheduledJobs/{scheduledJobId}', [RemoveScheduledJob::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('scheduledJobId'),
]);
Route::get('/scheduledJobRuns', [ListScheduledJobRuns::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'scheduledJob'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
