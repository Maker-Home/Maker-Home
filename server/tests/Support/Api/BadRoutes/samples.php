<?php

/*
 * Routes that break the rules, for the route walk's own test: an operation declared twice, one that
 * lacks its fresh proof, a controller not named for its operation, a path parameter nothing resolves,
 * and one that declares itself whole and takes its permission step off again.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;
use Tests\Support\Api\Operations\ReadSampleStatus;

Route::get('/health', ReadSampleStatus::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::none(),
]);
Route::get('/health', ReadSampleStatus::class)->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckScope::none(),
]);
Route::get('/unplanned/{unplannedId}', ReadSampleStatus::class)->middleware([
    CheckPermission::using(Permission::MembersPersonView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/unguarded', ReadSampleStatus::class)->middleware([
    CheckPermission::using(Permission::MembersPersonView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
])->withoutMiddleware(CheckPermission::class);
