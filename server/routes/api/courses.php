<?php

/*
 * The operations of the courses tag (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13): the courses, the
 * reusable definitions of classes, which the admins who schedule events read, make, change and retire,
 * with their defaults and their lines for the age bands. No operation here is public. Loaded under
 * /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Courses\ChangeCourse;
use App\Http\Controllers\Api\Courses\CreateCourse;
use App\Http\Controllers\Api\Courses\ListCourses;
use App\Http\Controllers\Api\Courses\ReadCourse;
use App\Http\Controllers\Api\Courses\RetireCourse;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

Route::get('/courses', [ListCourses::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsCourseView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/courses', [CreateCourse::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsCourseManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::AgeBandUnknown, RefusalCode::UnknownReference),
    KeepIdempotency::class,
    // A course sent twice by a person's hand is made once (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::get('/courses/{courseId}', [ReadCourse::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsCourseView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/courses/{courseId}', [ChangeCourse::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsCourseManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::AgeBandUnknown, RefusalCode::UnknownReference, RefusalCode::EventIncomplete),
]);
Route::delete('/courses/{courseId}', [RetireCourse::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::EventsCourseManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
