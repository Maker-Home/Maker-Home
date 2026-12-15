<?php

/*
 * The operations of the pay arrangements tag (docs/design.md INS-3): how the instructors of a program's classes,
 * and of one class, are paid, and each instructor's share of a class, set and cleared. Setting one is a
 * permission of its own, which the events role and the treasurer start with. Loaded under /api/v1 in the api
 * group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\PayArrangements\ClearSessionPayArrangement;
use App\Http\Controllers\Api\PayArrangements\SetProgramPayArrangement;
use App\Http\Controllers\Api\PayArrangements\SetSessionPayArrangement;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::put('/programs/{programId}/payArrangement', [SetProgramPayArrangement::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::NotAClass),
    RequireIfMatch::of('programId'),
]);
// A class's arrangement changes no more once it is canceled, nor once its attendance is submitted, but for
// one set of a class submitted with none set.
Route::put('/sessions/{sessionId}/payArrangement', [SetSessionPayArrangement::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused, RefusalCode::UnknownReference, RefusalCode::SessionCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::NotAClass),
    RequireIfMatch::of('sessionId'),
]);
Route::delete('/sessions/{sessionId}/payArrangement', [ClearSessionPayArrangement::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SessionCanceled, RefusalCode::AttendanceSubmitted, RefusalCode::NotAClass),
    RequireIfMatch::of('sessionId'),
]);
