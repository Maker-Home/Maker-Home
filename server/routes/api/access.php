<?php

/*
 * The operations of the access tag (docs/design.md ACC-8, ACC-13, SEC-8): the access check a reader makes
 * for a credential it scanned, and the reading of the access record. The check is counted by the key that
 * asks and by nothing else: a credential is never counted by its value. Loaded under /api/v1 in the api
 * group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Access\CheckAccess;
use App\Http\Controllers\Api\Access\ListAccessRecords;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::post('/access/check', [CheckAccess::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::AccessCheckStart),
    RateLimit::using(RateLimitClass::AccessCheck),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/accessRecords', [ListAccessRecords::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::AccessRecordView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
