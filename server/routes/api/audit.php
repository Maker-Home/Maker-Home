<?php

/*
 * The operations of the audit tag (docs/design.md AUD-7, LOG-4): the audit trail and the stored log,
 * searched. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Audit\ListAuditEntries;
use App\Http\Controllers\Api\Audit\ListAuditTransactions;
use App\Http\Controllers\Api\Audit\ListLogEntries;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/auditEntries', [ListAuditEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The trail read by transaction: the entries' own permission, since it shows the same entries.
Route::get('/auditTransactions', [ListAuditTransactions::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'auditEntry'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/logEntries', [ListLogEntries::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
