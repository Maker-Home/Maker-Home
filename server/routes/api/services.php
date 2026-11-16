<?php

/*
 * The operations of the services tag (docs/design.md SVC-1 to SVC-3, SVC-12): extra services with the
 * terms each is offered on and how many units are free, which anyone may read, and their numbered units.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Services\AddServiceUnit;
use App\Http\Controllers\Api\Services\ChangeService;
use App\Http\Controllers\Api\Services\ChangeServiceUnit;
use App\Http\Controllers\Api\Services\CreateService;
use App\Http\Controllers\Api\Services\ListServices;
use App\Http\Controllers\Api\Services\ListServiceUnits;
use App\Http\Controllers\Api\Services\ReadService;
use App\Http\Controllers\Api\Services\RetireServiceUnit;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/services', [ListServices::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/services', [CreateService::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyServiceManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused),
    AnswerStatus::using(201),
]);
Route::get('/services/{serviceId}', [ReadService::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::patch('/services/{serviceId}', [ChangeService::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyServiceManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused),
]);
Route::get('/services/{serviceId}/units', [ListServiceUnits::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceUnitView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/services/{serviceId}/units', [AddServiceUnit::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceUnitManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ServiceNotNumbered, RefusalCode::UnitNumberTaken),
    AnswerStatus::using(201),
]);
Route::patch('/serviceUnits/{serviceUnitId}', [ChangeServiceUnit::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceUnitManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitNumberTaken),
]);
Route::delete('/serviceUnits/{serviceUnitId}', [RetireServiceUnit::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersServiceUnitManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitHeld),
]);
