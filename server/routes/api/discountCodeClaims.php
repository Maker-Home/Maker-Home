<?php

/*
 * The operations of the discount code claims tag (docs/design.md PAY-17): the claims of a discount
 * code listed, and one released. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\DiscountCodeClaims\ListDiscountCodeClaims;
use App\Http\Controllers\Api\DiscountCodeClaims\ReleaseDiscountCodeClaim;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/discountCodes/{discountCodeId}/claims', [ListDiscountCodeClaims::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'discountCodeClaim'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/discountCodeClaims/{discountCodeClaimId}', [ReleaseDiscountCodeClaim::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
