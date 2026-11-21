<?php

/*
 * The operations of the access tag (docs/design.md ACC-8, ACC-9, ACC-13, ACC-14, SEC-8, EVT-37): the access
 * check a reader makes for a credential it scanned, or another system's ask, a reader's end of a tool session it opened, the reading of the
 * access record, and of an event's, of the tool sessions, and of who is in the building. The check and the
 * end are counted by the key that asks and by nothing else: a credential is never counted by its value. Loaded under /api/v1 in the api
 * group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Access\CheckAccess;
use App\Http\Controllers\Api\Access\EndToolSession;
use App\Http\Controllers\Api\Access\ListAccessRecords;
use App\Http\Controllers\Api\Access\ListEventAccessRecords;
use App\Http\Controllers\Api\Access\ListPresences;
use App\Http\Controllers\Api\Access\ListToolSessions;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::post('/access/check', [CheckAccess::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessCheckStart),
    RateLimit::countingMarkedAnswers(RateLimitClass::AccessCheck),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
// A reader ends a tool session it opened: a session it did not open, or any caller but its key, is not
// found, a failure the key's failure limit counts, as the check's guesses are.
Route::put('/toolSessions/{toolSessionId}/end', [EndToolSession::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessCheckStart),
    RateLimit::using(RateLimitClass::AccessCheck),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
    AnswerStatus::using(204),
]);
Route::get('/toolSessions', [ListToolSessions::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::AccessRecordView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything, TokenScope::AccessRead),
]);
Route::get('/accessRecords', [ListAccessRecords::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::AccessRecordView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/events/{eventId}/accessRecords', [ListEventAccessRecords::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationViewAll),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/presences', [ListPresences::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessPresenceView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::AccessRead),
    DeclareRefusals::using(RefusalCode::UnknownReference),
]);
