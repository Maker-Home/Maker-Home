<?php

/*
 * The operations of the access tag (docs/design.md ACC-8, ACC-9, ACC-13, ACC-14, SEC-8, EVT-37): the access
 * check a reader makes for a credential it scanned, or another system's ask, a reader's end of a tool session it opened, the reading of the
 * access record, of the tool sessions, and of who is in the building. The check and the
 * end are counted by the key that asks and by nothing else: a credential is never counted by its value. Loaded under /api/v1 in the api
 * group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Access\CheckAccess;
use App\Http\Controllers\Api\Access\EndToolSession;
use App\Http\Controllers\Api\Access\ListAccessRecords;
use App\Http\Controllers\Api\Access\ListPresences;
use App\Http\Controllers\Api\Access\ListToolSessions;
use App\Http\Controllers\Api\Access\ReadPresencePhoto;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::post('/access/check', [CheckAccess::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::countingMarkedResponses(RateLimitClass::AccessCheck),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
// A reader ends a tool session it opened: a session it did not open, or any caller but its key, is not
// found, a failure the key's failure limit counts, as the check's guesses are.
Route::post('/toolSessions/{toolSessionId}/end', [EndToolSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::AccessCheck),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
    SetResponseStatus::using(204),
]);
Route::get('/toolSessions', [ListToolSessions::class, '__invoke'])->middleware([
    CheckPermission::byPath(eachRecord: true), AlsoAsks::using('access.tool.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything, TokenScope::AccessRead),
]);
Route::get('/accessRecords', [ListAccessRecords::class, '__invoke'])->middleware([
    CheckPermission::byPath(eachRecord: true), AlsoAsks::using('access.tool.view', 'access.area.view', 'access.hardware.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/presences', [ListPresences::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::AccessRead),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
// The photo the roster shows of a person known to be 18 or older, by the id of its file, under the roster's
// own permission, so a wall display showing who's here reads it (HW-10, HW-14).
Route::get('/presencePhotos/{presencePhotoId}', [ReadPresencePhoto::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'presence'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::AccessRead),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
