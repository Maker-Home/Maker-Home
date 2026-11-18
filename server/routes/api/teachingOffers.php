<?php

/*
 * The operations of the teaching offers tag (docs/design.md EVT-18, W-51): one of a course's instructors
 * offering to teach the course or a class of it that needs a teacher, a person's own offers and every one
 * for an admin who runs events, an admin accepting one, and withdrawing or declining one. Loaded under
 * /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\TeachingOffers\AcceptTeachingOffer;
use App\Http\Controllers\Api\TeachingOffers\ListPersonTeachingOffers;
use App\Http\Controllers\Api\TeachingOffers\ListTeachingOffers;
use App\Http\Controllers\Api\TeachingOffers\OfferToTeach;
use App\Http\Controllers\Api\TeachingOffers\WithdrawTeachingOffer;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// A person the caller may not be given is answered not found, as an id that names nobody (R129).
Route::post('/people/{personId}/teachingOffers', [OfferToTeach::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsTeachingOfferOffer),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::NotCourseInstructor, RefusalCode::TeacherNotNeeded, RefusalCode::AlreadyOffered),
    // A repeat answers the offer the first call made, and makes no second one.
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
Route::get('/people/{personId}/teachingOffers', [ListPersonTeachingOffers::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsTeachingOfferView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/teachingOffers', [ListTeachingOffers::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsTeachingOfferView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// An offer of a person the caller may not reach is answered not found, as an id that names nothing. It is
// decided by a person, who also holds what making the class or naming its instructor itself asks.
Route::post('/teachingOffers/{teachingOfferId}/acceptance', [AcceptTeachingOffer::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsTeachingOfferDecide),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OfferEnded, RefusalCode::UnknownReference, RefusalCode::AreaClash, RefusalCode::NotCourseInstructor, RefusalCode::EventCanceled),
    // A repeat answers the offer as the first call accepted it, and makes no second class.
    KeepIdempotency::class,
]);
// Its instructor withdraws it with what they hold over their own; declining another's is decided by a
// person, and asks events.teachingOffer.decide beside it.
Route::delete('/teachingOffers/{teachingOfferId}', [WithdrawTeachingOffer::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsTeachingOfferManage),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
