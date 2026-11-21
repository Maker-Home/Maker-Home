<?php

/*
 * The operations of the imports tag (docs/design.md MIG-2, MIG-3, MIG-6, MIG-29): the runs of an import,
 * their comparison and what they could not place, linking such a record to a person by hand and
 * undoing such a link, settling a record the source no longer gives, and bringing one person up to date
 * and reading how that went. Loaded under
 * /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Imports\LinkImportedRecord;
use App\Http\Controllers\Api\Imports\ListImportRuns;
use App\Http\Controllers\Api\Imports\ListUnplacedRecords;
use App\Http\Controllers\Api\Imports\ReadImportRun;
use App\Http\Controllers\Api\Imports\ReadPersonImportRefresh;
use App\Http\Controllers\Api\Imports\RefreshPersonFromImport;
use App\Http\Controllers\Api\Imports\SettleGoneImportRecord;
use App\Http\Controllers\Api\Imports\StartImportRun;
use App\Http\Controllers\Api\Imports\UnlinkImportedRecord;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/importRuns', [ListImportRuns::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemImportView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/importRuns', [StartImportRun::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemImportRun),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RunInProgress, RefusalCode::UnknownReference, RefusalCode::Unavailable),
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/importRuns/{importRunId}', [ReadImportRun::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemImportView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/importRuns/{importRunId}/unplacedRecords', [ListUnplacedRecords::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemImportView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/people/{personId}/importRefreshes', [RefreshPersonFromImport::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersPersonRefresh),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RunInProgress, RefusalCode::Unavailable),
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/people/{personId}/importLinks', [LinkImportedRecord::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::SystemImportRun),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RunInProgress, RefusalCode::Unavailable),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/importRefreshes/{importRunId}', [ReadPersonImportRefresh::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersPersonRefresh),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/people/{personId}/importLinks/{pluginId}', [UnlinkImportedRecord::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemImportRun),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RunInProgress, RefusalCode::Unavailable),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::post('/importSettlements', [SettleGoneImportRecord::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemImportRun),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::RunInProgress, RefusalCode::InChargeElsewhere, RefusalCode::StillDependedOn, RefusalCode::Unavailable),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
