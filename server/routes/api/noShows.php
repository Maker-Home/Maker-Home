<?php

/*
 * The operations of the no-shows tag (docs/design.md EVT-21, QUE-3): the blocks from registering that
 * missed classes call for, listed and read by an admin who sees events, as a person's history of no-shows
 * is, and approved, declined or ended early by an admin who decides them; and a no-show excused, or its
 * excuse cleared, by the same admin; and a no-show appealed by its person, their guardian or the link its
 * notice carries, the appeal read and declined by those admins (EVT-22).
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\NoShows\AppealNoShow;
use App\Http\Controllers\Api\NoShows\ApproveRegistrationBlock;
use App\Http\Controllers\Api\NoShows\ClearNoShowExcuse;
use App\Http\Controllers\Api\NoShows\DeclineNoShowAppeal;
use App\Http\Controllers\Api\NoShows\DeclineRegistrationBlock;
use App\Http\Controllers\Api\NoShows\EndRegistrationBlock;
use App\Http\Controllers\Api\NoShows\ExcuseNoShow;
use App\Http\Controllers\Api\NoShows\ListPersonNoShows;
use App\Http\Controllers\Api\NoShows\ListRegistrationBlocks;
use App\Http\Controllers\Api\NoShows\ReadNoShowAppeal;
use App\Http\Controllers\Api\NoShows\ReadRegistrationBlock;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// A block whose person the caller may not name is left out of every page.
Route::get('/registrationBlocks', [ListRegistrationBlocks::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/registrationBlocks/{registrationBlockId}', [ReadRegistrationBlock::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Decided by a person or a key: a repeat answers the first approval, and approves nothing twice.
Route::post('/registrationBlocks/{registrationBlockId}/approval', [ApproveRegistrationBlock::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockDecide),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RegistrationBlockDecided, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('registrationBlockId'),
]);
Route::post('/registrationBlocks/{registrationBlockId}/decline', [DeclineRegistrationBlock::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockDecide),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RegistrationBlockDecided, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('registrationBlockId'),
]);
// Only a block that holds now is ended.
Route::put('/registrationBlocks/{registrationBlockId}/end', [EndRegistrationBlock::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockDecide),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::RegistrationBlockDecided, RefusalCode::Unavailable),
    RequireIfMatch::of('registrationBlockId'),
]);
// A registration whose person the caller may not name is answered as one that does not exist.
Route::put('/eventRegistrations/{eventRegistrationId}/noShowExcuse', [ExcuseNoShow::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockDecide),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotANoShow, RefusalCode::Unavailable),
    RequireIfMatch::of('eventRegistrationId'),
]);
Route::delete('/eventRegistrations/{eventRegistrationId}/noShowExcuse', [ClearNoShowExcuse::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockDecide),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('eventRegistrationId'),
]);
// A person whose name the caller may not see is answered as one that does not exist.
Route::get('/people/{personId}/noShows', [ListPersonNoShows::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsRegistrationBlockView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The person, their guardian, or the link the no-show's notice carries, which the appeal spends (SEC-32). A
// repeat answers the first appeal, and appeals nothing twice.
Route::post('/eventRegistrations/{eventRegistrationId}/noShowAppeals', [AppealNoShow::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationAppealNoShow),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::NoShowAppealLink),
    // Unavailable while the update that keeps appeals has not run.
    DeclareRefusals::using(RefusalCode::NotANoShow, RefusalCode::AppealClosed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// An appeal whose person the caller may not name is answered as one that does not exist.
Route::get('/noShowAppeals/{noShowAppealId}', [ReadNoShowAppeal::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Decided by a person or a key: a repeat answers the first decline, and tells nobody twice.
Route::post('/noShowAppeals/{noShowAppealId}/decline', [DeclineNoShowAppeal::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsRegistrationBlockDecide),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AppealClosed, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('noShowAppealId'),
]);
