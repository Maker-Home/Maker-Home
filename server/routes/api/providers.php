<?php

/*
 * The operations of the providers tag (docs/design.md INT-2, INT-4, INT-6, INT-11, INT-12, INT-15,
 * ADM-4): the installed providers, their settings, their state, their test and their faults. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Providers\ChangeProviderSettings;
use App\Http\Controllers\Api\Providers\ChangeProviderState;
use App\Http\Controllers\Api\Providers\ListProviderFaults;
use App\Http\Controllers\Api\Providers\ListProviders;
use App\Http\Controllers\Api\Providers\ReadProvider;
use App\Http\Controllers\Api\Providers\TestProvider;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/providers', [ListProviders::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemProviderView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/providers/{providerId}', [ReadProvider::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemProviderView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/providers/{providerId}/settings', [ChangeProviderSettings::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemProviderChangeKeys),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Each),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AddressRefused),
]);
Route::put('/providers/{providerId}/state', [ChangeProviderState::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemProviderManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Each),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::StillDependedOn, RefusalCode::InterfaceVersionMismatch, RefusalCode::RealSystemInDevelopment),
]);
Route::post('/providers/{providerId}/tests', [TestProvider::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemProviderManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AddressRefused),
    KeepIdempotency::class,
]);
Route::get('/providers/{providerId}/faults', [ListProviderFaults::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemProviderView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
