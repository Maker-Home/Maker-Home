<?php

/*
 * The operations of the activity tag (docs/design.md ADM-2, R525): a person's activity, one list in time
 * order, merged from the records each part keeps. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Activity\ListPersonActivity;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
// The operation asks no reauthentication of its own: a type that asks one is held back without it, and named.
Route::get('/people/{personId}/activity', [ListPersonActivity::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MembersActivityView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
