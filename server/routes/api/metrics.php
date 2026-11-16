<?php

/*
 * The operations of the metrics tag (docs/design.md REP-1, REP-6, P6): the numbers to watch, each worked
 * out when asked. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Metrics\ListMetrics;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/metrics', [ListMetrics::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::ReportsMetricView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
