<?php

/*
 * The operations of the access tag (docs/design.md ACC-8, ACC-13): the access check a reader makes for
 * a credential it scanned. It is counted by the key that asks and by nothing else: a credential is never
 * counted by its value. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Access\CheckAccess;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::post('/access/check', [CheckAccess::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessCheckStart),
    RateLimit::using(RateLimitClass::AccessCheck),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
