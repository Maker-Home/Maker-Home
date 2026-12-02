<?php

/*
 * The operations of the rateLimits tag (docs/design.md SEC-7, SEC-28, SEC-29): what is being limited,
 * and an item of the security events queue. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\RateLimits\ListRateLimitHits;
use App\Http\Controllers\Api\RateLimits\ReadSecurityEvent;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/rateLimitHits', [ListRateLimitHits::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'securityEvent'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/securityEvents/{securityEventId}', [ReadSecurityEvent::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
