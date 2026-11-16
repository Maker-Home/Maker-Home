<?php

/*
 * The operations of the frontendClaims tag (docs/design.md MIG-4, W-72, API-13, SEC-16, SEC-32): a
 * first-party frontend opens a claim's link, claims the record with a first password, and asks for a
 * claim's link to an address of the person's own, each for the browser whose handle it states. Loaded
 * under /api/v1 in the api group and, the file's name beginning `frontend`, behind the first-party step.
 * Each takes the key alone.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Controllers\Api\FrontendClaims\ClaimRecord;
use App\Http\Controllers\Api\FrontendClaims\OpenClaimLink;
use App\Http\Controllers\Api\FrontendClaims\RequestClaimLink;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::post('/frontendClaims/openedLinks', [OpenClaimLink::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking),
]);
Route::post('/frontendClaims/claims', [ClaimRecord::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking, RefusalCode::ClaimNeedsOwnAddress),
    KeepsOwnTransactions::class,
]);
Route::post('/frontendClaims/linkRequests', [RequestClaimLink::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::SignIn),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing, RefusalCode::LinkNotWorking),
    AnswerStatus::using(202),
]);
