<?php

/*
 * The operations of the instructor pay tag (docs/design.md INS-3): how the instructors of a course's
 * classes, and of one class, are paid, and each instructor's share of a class. Setting one is a permission
 * apart from the levels, which the events role and the treasurer start with; a key holds none of it. The
 * arrangements are read on a course and on a class, by a caller who sees money or may set them. Loaded under /api/v1 in
 * the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\InstructorPay\ClearEventPayArrangement;
use App\Http\Controllers\Api\InstructorPay\SetCoursePayArrangement;
use App\Http\Controllers\Api\InstructorPay\SetEventPayArrangement;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::put('/courses/{courseId}/payArrangement', [SetCoursePayArrangement::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPayArrangementSet),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused),
]);
// A class's arrangement changes no more once it is canceled, nor once its attendance is submitted, but for
// one set of a class submitted with none set.
Route::put('/events/{eventId}/payArrangement', [SetEventPayArrangement::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPayArrangementSet),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted),
]);
Route::delete('/events/{eventId}/payArrangement', [ClearEventPayArrangement::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyPayArrangementSet),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::EventCanceled, RefusalCode::AttendanceSubmitted),
]);
