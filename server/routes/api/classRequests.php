<?php

/*
 * The operations of the class requests tag (docs/design.md EVT-17, POR-8): a person asking for a course
 * to be scheduled or suggesting a class, a person's own requests and every one for an admin who runs
 * events, changing a request, and withdrawing or closing one. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\ClassRequests\ChangeClassRequest;
use App\Http\Controllers\Api\ClassRequests\ListClassRequests;
use App\Http\Controllers\Api\ClassRequests\ListPersonClassRequests;
use App\Http\Controllers\Api\ClassRequests\RequestClass;
use App\Http\Controllers\Api\ClassRequests\WithdrawClassRequest;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Services\ClassRequests\CourseAsks;
use Illuminate\Support\Facades\Route;

// A person the caller may not be given is answered not found, as an id that names nobody (R129).
Route::post('/people/{personId}/classRequests', [RequestClass::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsClassRequestRequest),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    // A course's answer tells a caller these scopes shut out that asking would refuse them.
    CheckScope::using(...CourseAsks::ASKING_SCOPES),
    DeclareRefusals::using(RefusalCode::AudienceExcludes, RefusalCode::UnknownReference, RefusalCode::ClassScheduled, RefusalCode::AlreadyRequested, RefusalCode::OverLimit),
    // A repeat answers the request the first call made, and makes no second one.
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/people/{personId}/classRequests', [ListPersonClassRequests::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsClassRequestView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/classRequests', [ListClassRequests::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsClassRequestView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A request of a person the caller may not reach is answered not found, as an id that names nothing.
Route::patch('/classRequests/{classRequestId}', [ChangeClassRequest::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsClassRequestManage),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::ClassScheduled, RefusalCode::AlreadyRequested),
    RequireIfMatch::of('classRequestId'),
]);
Route::delete('/classRequests/{classRequestId}', [WithdrawClassRequest::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::EventsClassRequestManage),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
    RequireIfMatch::of('classRequestId'),
]);
