<?php

/*
 * The operations of the system tag (docs/design.md OPS-4, OPS-9, API-9, ADM-17): the health address, the
 * published specification, and what the organization calls itself, which are public; and where the system
 * stands and the list of the database's migrations, which an admin who reads the jobs reads. Loaded under
 * /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\System\ListMigrations;
use App\Http\Controllers\Api\System\ReadHealth;
use App\Http\Controllers\Api\System\ReadOrganization;
use App\Http\Controllers\Api\System\ReadSpecification;
use App\Http\Controllers\Api\System\ReadSystemStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/health', [ReadHealth::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/specification', [ReadSpecification::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/organization', [ReadOrganization::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/systemStatus', [ReadSystemStatus::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/migrations', [ListMigrations::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemJobView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
