<?php

/*
 * The operations of the hooks tag that the hooks part builds (docs/design.md INT-8, ADM-5): the outgoing
 * webhook subscriptions and their delivery log, each list with the read of a record's place in it. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Hooks\AddWebhookSubscription;
use App\Http\Controllers\Api\Hooks\ChangeWebhookSubscription;
use App\Http\Controllers\Api\Hooks\ListWebhookDeliveries;
use App\Http\Controllers\Api\Hooks\ListWebhookSubscriptions;
use App\Http\Controllers\Api\Hooks\ReadWebhookDelivery;
use App\Http\Controllers\Api\Hooks\ReadWebhookDeliveryNeighbors;
use App\Http\Controllers\Api\Hooks\ReadWebhookSubscription;
use App\Http\Controllers\Api\Hooks\ReadWebhookSubscriptionNeighbors;
use App\Http\Controllers\Api\Hooks\RemoveWebhookSubscription;
use App\Http\Controllers\Api\Hooks\ReplayWebhookDelivery;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/webhookSubscriptions', [ListWebhookSubscriptions::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/webhookSubscriptions', [AddWebhookSubscription::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('reports.reportRun.exportPersonalData'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AddressRefused, RefusalCode::ExportPermissionNeeded),
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/webhookSubscriptions/{webhookSubscriptionId}', [ReadWebhookSubscription::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/webhookSubscriptions/{webhookSubscriptionId}/neighbors', [ReadWebhookSubscriptionNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'webhookSubscription'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/webhookSubscriptions/{webhookSubscriptionId}', [ChangeWebhookSubscription::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('reports.reportRun.exportPersonalData'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AddressRefused, RefusalCode::ExportPermissionNeeded),
    RequireIfMatch::of('webhookSubscriptionId'),
]);
Route::delete('/webhookSubscriptions/{webhookSubscriptionId}', [RemoveWebhookSubscription::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('webhookSubscriptionId'),
]);
Route::get('/webhookDeliveries', [ListWebhookDeliveries::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/webhookDeliveries/{webhookDeliveryId}', [ReadWebhookDelivery::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/webhookDeliveries/{webhookDeliveryId}/neighbors', [ReadWebhookDeliveryNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'webhookDelivery'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/webhookDeliveries/{webhookDeliveryId}/replay', [ReplayWebhookDelivery::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
