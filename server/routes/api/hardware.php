<?php

/*
 * The operations of the hardware tag (docs/design.md D38, HW-3, R519, R576, INT-14): what the organization
 * attaches or places, where it is located, what it reads, what it shows and its demonstration. Loaded
 * under /api/v1 in the api group. A piece is set up by making an integration key tied to it, under the
 * integration keys. A check-in tablet is pointed at a class under the class's path, and asked of the
 * class as a check-in is, never of the hardware (HW-11). The releases hardware takes from the server, the
 * order for a piece to run one, the two reads a piece makes of the release it is ordered to run with its
 * own key, its report of its own health (HW-15), and a check-in tablet's signature request from a credential
 * scanned at it (HW-12).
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
use App\Http\Controllers\Api\Hardware\CreateHardwareSignatureRequest;
use App\Http\Controllers\Api\Hardware\ListEventCheckInTablets;
use App\Http\Controllers\Api\Hardware\ListHardware;
use App\Http\Controllers\Api\Hardware\ListHardwareReleases;
use App\Http\Controllers\Api\Hardware\PointCheckInTablet;
use App\Http\Controllers\Api\Hardware\ReadHardware;
use App\Http\Controllers\Api\Hardware\ReadHardwareReleaseProgram;
use App\Http\Controllers\Api\Hardware\ReadHardwareReleaseStatement;
use App\Http\Controllers\Api\Hardware\ReleaseCheckInTablet;
use App\Http\Controllers\Api\Hardware\RemoveHardwareRelease;
use App\Http\Controllers\Api\Hardware\ReportHardwareHealth;
use App\Http\Controllers\Api\Hardware\RetireHardware;
use App\Http\Controllers\Api\Hardware\SetHardwareCredentialTypes;
use App\Http\Controllers\Api\Hardware\SetHardwareDemonstration;
use App\Http\Controllers\Api\Hardware\SetHardwareLocation;
use App\Http\Controllers\Api\Hardware\SetHardwareRelease;
use App\Http\Controllers\Api\Hardware\SetHardwareScreen;
use App\Http\Controllers\Api\Hardware\UploadHardwareRelease;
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
// The releases (HW-15). A release belongs to no area: any caller who may see hardware lists every one, and
// only one who may manage all hardware uploads or deletes one.
Route::get('/hardwareReleases', [ListHardwareReleases::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::AccessHardwareView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A release is never changed, and the same version and program sent again is answered with the one on file.
Route::put('/hardwareTypes/{hardwareType}/releases/{releaseVersion}', [UploadHardwareRelease::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// A release is never changed, so it has no version to compare: it is taken from the type's set by its id.
// One a piece states it runs is kept.
Route::delete('/hardwareReleases/{hardwareReleaseId}', [RemoveHardwareRelease::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::StillInUse),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
Route::put('/hardware/{hardwareId}/release', [SetHardwareRelease::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessHardwareManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('hardwareId'),
]);
// Read by a piece with its own key and no permission, as its state read is: public, each refusing a call
// with no key, and answering anything but the release its piece is ordered to run as not found.
Route::get('/hardware/current/releases/{releaseVersion}/statement', [ReadHardwareReleaseStatement::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::Integration),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NoCredential),
]);
Route::get('/hardware/current/releases/{releaseVersion}/program', [ReadHardwareReleaseProgram::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::Integration),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NoCredential),
]);
// A piece reports its health with its own key and no permission, gated as its two reads of a release are. A
// report replaces the last, so a repeat changes nothing.
Route::put('/hardware/current/health', [ReportHardwareHealth::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::Integration),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NoCredential, RefusalCode::NotFound),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
    AnswerStatus::using(204),
]);
// A check-in tablet's key makes a signature request from the badge or the class pass a person scans at it
// (HW-12), pointed at a class or not: any other caller is answered as not found. Each refusal counts against
// the key in the check-in class, shared with its check-ins, and a repeat answers the first request and its
// secret.
Route::post('/hardware/current/signatureRequests', [CreateHardwareSignatureRequest::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsSignatureRequestMake),
    RateLimit::using(RateLimitClass::CheckIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CredentialNotAccepted, RefusalCode::AlreadySigned, RefusalCode::NotFound),
    KeepIdempotency::class,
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
