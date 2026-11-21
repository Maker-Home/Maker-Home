<?php

/*
 * The operations of the hardware tag (docs/design.md D38, R586, R519, R576, INT-14): what the organization
 * attaches or places, where it is located, what it reads, its set-up code, the key the hardware is given for it, what it shows and its
 * demonstration. Loaded under /api/v1 in the api group. The hand-in of a set-up code is at
 * /hardwareKeys, the collection of what it makes, and takes no credential. A check-in tablet is pointed at a
 * class under the class's path, and asked of the class as a check-in is, never of the hardware (HW-11).
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Hardware\AddHardware;
use App\Http\Controllers\Api\Hardware\ChangeHardware;
use App\Http\Controllers\Api\Hardware\ClearHardwareDemonstration;
use App\Http\Controllers\Api\Hardware\ClearHardwareLocation;
use App\Http\Controllers\Api\Hardware\ListEventCheckInTablets;
use App\Http\Controllers\Api\Hardware\ListHardware;
use App\Http\Controllers\Api\Hardware\PointCheckInTablet;
use App\Http\Controllers\Api\Hardware\ReadHardware;
use App\Http\Controllers\Api\Hardware\ReleaseCheckInTablet;
use App\Http\Controllers\Api\Hardware\RetireHardware;
use App\Http\Controllers\Api\Hardware\RevokeHardwareKey;
use App\Http\Controllers\Api\Hardware\SetHardwareCredentialTypes;
use App\Http\Controllers\Api\Hardware\SetHardwareDemonstration;
use App\Http\Controllers\Api\Hardware\SetHardwareLocation;
use App\Http\Controllers\Api\Hardware\SetHardwareScreen;
use App\Http\Controllers\Api\Hardware\SetUpHardware;
use App\Http\Controllers\Api\Hardware\StartHardwareSetUp;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/hardware', [ListHardware::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::AccessHardwareView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/hardware', [AddHardware::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::LocationFull, RefusalCode::Unavailable),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/hardware/{hardwareId}', [ReadHardware::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/hardware/{hardwareId}', [ChangeHardware::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('hardwareId'),
]);
Route::delete('/hardware/{hardwareId}', [RetireHardware::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('hardwareId'),
]);
Route::post('/hardware/{hardwareId}/setUps', [StartHardwareSetUp::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AlreadySetUp, RefusalCode::Unavailable),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/hardware/{hardwareId}/key', [RevokeHardwareKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('hardwareId'),
]);
Route::put('/hardware/{hardwareId}/location', [SetHardwareLocation::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::LocationFull),
    RequireIfMatch::of('hardwareId'),
]);
Route::put('/hardware/{hardwareId}/credentialTypes', [SetHardwareCredentialTypes::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('hardwareId'),
]);
Route::delete('/hardware/{hardwareId}/location', [ClearHardwareLocation::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('hardwareId'),
]);
Route::put('/hardware/{hardwareId}/screen', [SetHardwareScreen::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('hardwareId'),
]);
Route::put('/hardware/{hardwareId}/demonstration', [SetHardwareDemonstration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('hardwareId'),
]);
Route::delete('/hardware/{hardwareId}/demonstration', [ClearHardwareDemonstration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('hardwareId'),
]);
Route::post('/hardwareKeys', [SetUpHardware::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::HardwareSetUp),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFound),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// The check-in tablets a class's page points (HW-11): asked of the class, by whoever checks people in to it,
// and the tablet in the path is resolved under the class, so seeing hardware is not asked.
Route::get('/events/{eventId}/checkInTablets', [ListEventCheckInTablets::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsCheckInMake),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsRead),
]);
// Pointing a tablet already pointed here changes nothing, so a repeat is answered as it stands.
Route::put('/events/{eventId}/checkInTablets/{hardwareId}', [PointCheckInTablet::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsCheckInMake),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsChange),
    DeclareRefusals::using(RefusalCode::TakenByAnother, RefusalCode::EventCanceled, RefusalCode::EventEnded),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// A tablet that does not reach this class is answered the same, and nothing is written.
Route::delete('/events/{eventId}/checkInTablets/{hardwareId}', [ReleaseCheckInTablet::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsCheckInMake),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::EventsChange),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
