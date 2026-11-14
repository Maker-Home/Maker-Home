<?php

/*
 * The operations of the printed codes tag (docs/design.md ACC-4, SEC-10, SEC-59): a person's printed codes,
 * listed without their texts, made one at a time behind a fresh proof and shown once, and revoked one by
 * one. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\PrintedCodes\ListPrintedCodes;
use App\Http\Controllers\Api\PrintedCodes\MakePrintedCode;
use App\Http\Controllers\Api\PrintedCodes\RevokePrintedCode;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/printedCodes', [ListPrintedCodes::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::AccessPrintedCodeView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
// No idempotency key: a kept answer would hold the code. The proof counts for one call (SEC-59).
Route::post('/people/{personId}/printedCodes', [MakePrintedCode::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::AccessPrintedCodeManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Each),
    CheckScope::using(TokenScope::Everything),
    AnswerStatus::using(201),
]);
Route::delete('/people/{personId}/printedCodes/{printedCodeId}', [RevokePrintedCode::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::AccessPrintedCodeManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
