<?php

/*
 * The operations of the areas tag (docs/design.md ACC-29, ACC-12, R598, D284, D285): the areas that
 * access is controlled to, each inside another or at the top, the mark that takes one out of service with
 * everything inside it, what each requires (CERT-2) and its line for each age band, which holds for
 * everything inside it too (AGE-4), and its weekly hours, which hold for everything inside it as well
 * (ACC-16). An area's steward keeps their own area and every area inside it. Loaded under /api/v1 in the
 * api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Areas\ChangeArea;
use App\Http\Controllers\Api\Areas\CreateArea;
use App\Http\Controllers\Api\Areas\ListAreas;
use App\Http\Controllers\Api\Areas\PreviewAreaRetirement;
use App\Http\Controllers\Api\Areas\ReadArea;
use App\Http\Controllers\Api\Areas\ReadAreaNeighbors;
use App\Http\Controllers\Api\Areas\RetireArea;
use App\Http\Controllers\Api\Areas\ReturnAreaToService;
use App\Http\Controllers\Api\Areas\SetAreaAgeLines;
use App\Http\Controllers\Api\Areas\SetAreaHours;
use App\Http\Controllers\Api\Areas\SetAreaRequirements;
use App\Http\Controllers\Api\Areas\TakeAreaOutOfService;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$rest = [
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$manage = static fn (string $permission): array => [$permission, ...$rest];
$mark = [CheckPermission::byPath(), ...$rest];
// Returning one to service asks a standing reauthentication; taking one out asks none (SEC-59).
$return = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/areas', [ListAreas::class, '__invoke'])->middleware([CheckPermission::byPath(eachRecord: true), AlsoAsks::using('access.area.edit'), ...$rest]);
Route::post('/areas', [CreateArea::class, '__invoke'])->middleware([
    CheckPermission::byPath(eachRecord: true),
    ...$rest,
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::ParentNotAllowed),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/areas/{areaId}', [ReadArea::class, '__invoke'])->middleware([CheckPermission::byPath(), ...$rest]);
Route::get('/areas/{areaId}/neighbors', [ReadAreaNeighbors::class, '__invoke'])->middleware([CheckPermission::byPath(resource: 'area'), AlsoAsks::using('access.area.edit'), ...$rest]);
Route::patch('/areas/{areaId}', [ChangeArea::class, '__invoke'])->middleware([...$manage(CheckPermission::byPath()), DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::ParentNotAllowed), RequireIfMatch::of('areaId')]);
// reauthenticationNeeded: a retiring that moves hardware or a certification asks what locating hardware or
// changing a certification asks (HW-5); areaClash: a coming event moved to a time the area that takes it is held (EVT-25).
Route::delete('/areas/{areaId}', [RetireArea::class, '__invoke'])->middleware([...$manage(CheckPermission::byPath()), DeclareRefusals::using(RefusalCode::StillInUse, RefusalCode::UnknownReference, RefusalCode::ParentNotAllowed, RefusalCode::LocationFull, RefusalCode::AreaClash, RefusalCode::ReauthenticationNeeded), RequireIfMatch::of('areaId')]);
Route::get('/areas/{areaId}/retirementPreview', [PreviewAreaRetirement::class, '__invoke'])->middleware($manage(CheckPermission::preview('retireArea')));
Route::post('/areas/{areaId}/takeOutOfService', [TakeAreaOutOfService::class, '__invoke'])->middleware([...$mark, DeclareRefusals::using(RefusalCode::Unavailable), RequireIfMatch::of('areaId')]);
Route::post('/areas/{areaId}/returnToService', [ReturnAreaToService::class, '__invoke'])->middleware([...$return, RequireIfMatch::of('areaId')]);
Route::put('/areas/{areaId}/requirements', [SetAreaRequirements::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'area'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('areaId'),
]);
Route::put('/areas/{areaId}/ageLines', [SetAreaAgeLines::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'area'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AgeBandUnknown, RefusalCode::Unavailable),
    RequireIfMatch::of('areaId'),
]);
Route::put('/areas/{areaId}/hours', [SetAreaHours::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'area'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('areaId'),
]);
