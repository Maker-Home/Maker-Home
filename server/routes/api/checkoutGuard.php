<?php

/*
 * The operations of the checkoutGuard tag (docs/design.md SEC-12, SEC-15, SEC-29): how public checkout
 * stands, which anyone may read; the pause an admin makes and resumes in one step; and the sources the
 * guard is alerting on. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\CheckoutGuard\ListCheckoutAlerts;
use App\Http\Controllers\Api\CheckoutGuard\PausePublicCheckout;
use App\Http\Controllers\Api\CheckoutGuard\ReadCheckoutState;
use App\Http\Controllers\Api\CheckoutGuard\ResumePublicCheckout;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/checkoutState', [ReadCheckoutState::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::put('/checkoutState/pause', [PausePublicCheckout::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemCheckoutManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('checkoutState'),
]);
Route::delete('/checkoutState/pause', [ResumePublicCheckout::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemCheckoutManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('checkoutState'),
]);
Route::get('/checkoutAlerts', [ListCheckoutAlerts::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemCheckoutView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
