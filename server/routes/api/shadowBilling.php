<?php

/*
 * The operations of the shadow billing tag (docs/design.md MIG-15, MIG-40): what this system would have
 * charged while the import source bills, set beside what the source charged. Loaded under /api/v1 in the
 * api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\ShadowBilling\ListShadowCharges;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// A row whose payer the caller may not be given, by name and money, is left out of the list (R129).
Route::get('/shadowCharges', [ListShadowCharges::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneySwitchView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
