<?php

/*
 * The operations of the integrationKeys tag (docs/design.md API-17, API-22, PRM-12, INT-14): the keys
 * made for programs and frontends, and the health of each. Loaded under /api/v1 in the api group. The
 * read of the calling key's own state stands before the read that takes an id, so `current` is never
 * read as one.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\IntegrationKeys\ChangeIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\ClearIntegrationKeyDemonstration;
use App\Http\Controllers\Api\IntegrationKeys\ListIntegrationKeys;
use App\Http\Controllers\Api\IntegrationKeys\MakeIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\ReadCurrentIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\ReadIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\ReplaceIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\RevokeIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\SetIntegrationKeyDemonstration;
use App\Http\Controllers\Api\IntegrationKeys\SetIntegrationKeyScreen;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/integrationKeys', [ListIntegrationKeys::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/integrationKeys', [MakeIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PermissionNotHeld, RefusalCode::PersonOnlyPermission, RefusalCode::ExportPermissionNeeded, RefusalCode::EndDateNeeded, RefusalCode::UnknownReference),
    AnswerStatus::using(201),
]);
Route::get('/integrationKeys/current', [ReadCurrentIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::Integration),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NoCredential),
]);
Route::get('/integrationKeys/{integrationKeyId}', [ReadIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/integrationKeys/{integrationKeyId}', [ChangeIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/integrationKeys/{integrationKeyId}', [RevokeIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/integrationKeys/{integrationKeyId}/replacements', [ReplaceIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PermissionNotHeld, RefusalCode::PersonOnlyPermission, RefusalCode::ExportPermissionNeeded, RefusalCode::EndDateNeeded),
    AnswerStatus::using(201),
]);
Route::put('/integrationKeys/{integrationKeyId}/screen', [SetIntegrationKeyScreen::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/integrationKeys/{integrationKeyId}/demonstration', [SetIntegrationKeyDemonstration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/integrationKeys/{integrationKeyId}/demonstration', [ClearIntegrationKeyDemonstration::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
