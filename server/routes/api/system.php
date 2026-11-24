<?php

/*
 * The operations of the system tag (docs/design.md OPS-4, OPS-9, API-9, ADM-17): the health address, the
 * published specification, and what the organization calls itself, which are public; and where the system
 * stands and the list of the database's migrations, which an admin who reads the jobs reads; and the
 * organization's logo, which whoever changes the settings sets and removes, and anyone reads; and retrying a
 * failed item of the job queue, beside the list it is retried from. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\System\ListMigrations;
use App\Http\Controllers\Api\System\ReadHealth;
use App\Http\Controllers\Api\System\ReadOrganization;
use App\Http\Controllers\Api\System\ReadOrganizationLogo;
use App\Http\Controllers\Api\System\ReadSpecification;
use App\Http\Controllers\Api\System\ReadSystemStatus;
use App\Http\Controllers\Api\System\RemoveOrganizationLogo;
use App\Http\Controllers\Api\System\RetryJobQueueItem;
use App\Http\Controllers\Api\System\SetOrganizationLogo;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/health', [ReadHealth::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/specification', [ReadSpecification::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::get('/organization', [ReadOrganization::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// The organization's one logo (OPS-9, SEC-17): set in place of the one it had, or removed, by whoever
// changes the settings. A PUT of a whole file in place of a whole file, so no idempotency key and no tag:
// the same logo sent twice leaves one.
Route::put('/organization/logo', [SetOrganizationLogo::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'setting'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::Unavailable),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::delete('/organization/logo', [RemoveOrganizationLogo::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'setting'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::Unavailable),
    AnswerStatus::using(204),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
// The logo, given to anyone, since every page and the sign-in pages draw it before anyone signs in.
Route::get('/organization/logos/{organizationLogoId}', [ReadOrganizationLogo::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::get('/systemStatus', [ReadSystemStatus::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'job'), AlsoAsks::using('system.pluginFault.view', 'system.pluginSetting.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/migrations', [ListMigrations::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'job'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/jobQueueItems/{jobQueueItemId}/retry', [RetryJobQueueItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotFailed, RefusalCode::NotRunnable),
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
