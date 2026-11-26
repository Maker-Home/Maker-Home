<?php

/*
 * The operations of the instructor applications tag (docs/design.md EVT-41): a member applying to teach a
 * course that needs more instructors, a person's own applications and every one for an admin who runs
 * events, an admin accepting or declining one, and the person withdrawing their own. Loaded under /api/v1
 * in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\InstructorApplications\AcceptInstructorApplication;
use App\Http\Controllers\Api\InstructorApplications\ApplyToTeach;
use App\Http\Controllers\Api\InstructorApplications\DeclineInstructorApplication;
use App\Http\Controllers\Api\InstructorApplications\ListInstructorApplications;
use App\Http\Controllers\Api\InstructorApplications\ListPersonInstructorApplications;
use App\Http\Controllers\Api\InstructorApplications\WithdrawInstructorApplication;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// A person the caller may not be given is answered not found, as an id that names nobody (R129).
Route::post('/people/{personId}/instructorApplications', [ApplyToTeach::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::UnknownReference, RefusalCode::AlreadyInstructor, RefusalCode::AlreadyApplied),
    // A repeat answers the application the first call made, and makes no second one.
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/instructorApplications', [ListPersonInstructorApplications::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/instructorApplications', [ListInstructorApplications::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// An application of a person the caller may not reach is answered not found, as an id that names nothing.
// It is decided by a caller who also manages courses and holds what granting the course's certification
// itself asks, after a recent reauthentication, as adding an instructor asks: defining the certification too,
// asked only where the course names none yet.
Route::post('/instructorApplications/{instructorApplicationId}/accept', [AcceptInstructorApplication::class, '__invoke'])->middleware([
    CheckPermission::byPath(namingPerson: []), AlsoAsks::using('events.courseInstructor.create', 'certifications.certificationHolding.create', 'certifications.certification.create'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ApplicationEnded, RefusalCode::UnknownReference, RefusalCode::NotGrantedByHand, RefusalCode::RequirementsNotMet, RefusalCode::RenewalMethodNotAllowed, RefusalCode::PermissionNotHeld, RefusalCode::OwnRecord, RefusalCode::Unavailable),
    // A repeat answers the application as the first call accepted it.
    KeepIdempotency::class,
    RequireIfMatch::of('instructorApplicationId'),
]);
// An admin who decides applications declines one with a reason; one of a person the caller may not reach
// is answered not found. A key's decline records the key.
Route::post('/instructorApplications/{instructorApplicationId}/decline', [DeclineInstructorApplication::class, '__invoke'])->middleware([
    CheckPermission::byPath(namingPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ApplicationEnded, RefusalCode::Unavailable),
    KeepIdempotency::class,
    RequireIfMatch::of('instructorApplicationId'),
]);
// The person alone withdraws their own; another person's application is answered as one that is not there.
Route::delete('/instructorApplications/{instructorApplicationId}', [WithdrawInstructorApplication::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own], namingPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('instructorApplicationId'),
]);
