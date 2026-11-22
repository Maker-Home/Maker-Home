<?php

/*
 * The operations of the integrationKeys tag (docs/design.md API-17, API-22, PRM-12, INT-14): the keys
 * made for programs and frontends, where each may be used from, and the health of each. Loaded under
 * /api/v1 in the api group. The read of the calling key's own state stands before the read that takes an id, so `current` is never
 * read as one.
 */

declare(strict_types=1);

use App\Enums\Catalogue\CredentialChange;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\IntegrationKeys\ChangeIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\ClearIntegrationKeyAllowedNetworks;
use App\Http\Controllers\Api\IntegrationKeys\ListIntegrationKeys;
use App\Http\Controllers\Api\IntegrationKeys\MakeIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\ReadCurrentIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\ReadIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\ReplaceIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\RevokeIntegrationKey;
use App\Http\Controllers\Api\IntegrationKeys\SetIntegrationKeyAllowedNetworks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\ChangesCredentials;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/integrationKeys', [ListIntegrationKeys::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/integrationKeys', [MakeIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    ChangesCredentials::using(CredentialChange::TokenOrKey),
    DeclareRefusals::using(RefusalCode::PermissionNotHeld, RefusalCode::ExportPermissionNeeded, RefusalCode::EndDateNeeded, RefusalCode::UnknownReference, RefusalCode::TakenByAnother),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/integrationKeys/current', [ReadCurrentIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::Integration),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NoCredential),
]);
Route::get('/integrationKeys/{integrationKeyId}', [ReadIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/integrationKeys/{integrationKeyId}', [ChangeIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('integrationKeyId'),
]);
Route::delete('/integrationKeys/{integrationKeyId}', [RevokeIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('integrationKeyId'),
]);
Route::post('/integrationKeys/{integrationKeyId}/replacements', [ReplaceIntegrationKey::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    ChangesCredentials::using(CredentialChange::TokenOrKey),
    DeclareRefusals::using(RefusalCode::PermissionNotHeld, RefusalCode::ExportPermissionNeeded, RefusalCode::EndDateNeeded),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::put('/integrationKeys/{integrationKeyId}/allowedNetworks', [SetIntegrationKeyAllowedNetworks::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('integrationKeyId'),
]);
Route::delete('/integrationKeys/{integrationKeyId}/allowedNetworks', [ClearIntegrationKeyAllowedNetworks::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemIntegrationKeyManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('integrationKeyId'),
]);
