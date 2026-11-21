<?php

/*
 * The operations of the rateLimits tag (docs/design.md SEC-7, SEC-28, SEC-29): what is being limited,
 * an item of the security events queue, and the blocked addresses. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\RateLimits\BlockAddress;
use App\Http\Controllers\Api\RateLimits\ListBlockedAddresses;
use App\Http\Controllers\Api\RateLimits\ListRateLimitHits;
use App\Http\Controllers\Api\RateLimits\ReadSecurityEvent;
use App\Http\Controllers\Api\RateLimits\UnblockAddress;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/rateLimitHits', [ListRateLimitHits::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemRateLimitView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/securityEvents/{securityEventId}', [ReadSecurityEvent::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemRateLimitView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/blockedAddresses', [ListBlockedAddresses::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemRateLimitView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/blockedAddresses', [BlockAddress::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemAddressBlock),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::OwnAddress, RefusalCode::Unavailable),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::delete('/blockedAddresses/{blockedAddressId}', [UnblockAddress::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemAddressBlock),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
