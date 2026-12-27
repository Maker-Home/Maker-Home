<?php

/*
 * The operations of the imports tag (MIG-2, MIG-3, MIG-6, MIG-29, ADM-1): the runs of an import, a run's
 * place in their list, their comparison and what they could not place, and settling a record the source
 * has stopped giving.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Imports\ListImportRunComparisonRows;
use App\Http\Controllers\Api\Imports\ListImportRuns;
use App\Http\Controllers\Api\Imports\ListUnplacedRecords;
use App\Http\Controllers\Api\Imports\ReadImportRun;
use App\Http\Controllers\Api\Imports\ReadImportRunNeighbors;
use App\Http\Controllers\Api\Imports\SettleGoneImportRecord;
use App\Http\Controllers\Api\Imports\StartImportRun;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/importRuns', [ListImportRuns::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/importRuns', [StartImportRun::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RunInProgress, RefusalCode::FullRunNeeded, RefusalCode::UnknownReference, RefusalCode::Unavailable),
    // A second press with the same key is answered with the first run, and starts none.
    KeepIdempotency::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/importRuns/{importRunId}', [ReadImportRun::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/importRuns/{importRunId}/comparisonRows', [ListImportRunComparisonRows::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'importRun'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/importRuns/{importRunId}/neighbors', [ReadImportRunNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'importRun'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/importRuns/{importRunId}/unplacedRecords', [ListUnplacedRecords::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'importRun'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/importRuns/settleGoneRecord', [SettleGoneImportRecord::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RunInProgress, RefusalCode::InChargeElsewhere, RefusalCode::StillDependedOn, RefusalCode::Unavailable),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
