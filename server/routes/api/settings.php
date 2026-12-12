<?php

/*
 * The operations of the settings tag (docs/design.md OPS-9, OPS-16, SEC-4, R133): the system settings,
 * read, changed and put back to their defaults, and the payment settings as their page reads them (PAY-4,
 * ADM-18), which asks a setting's view. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Settings\ChangeSetting;
use App\Http\Controllers\Api\Settings\ClearSetting;
use App\Http\Controllers\Api\Settings\ListSettings;
use App\Http\Controllers\Api\Settings\ReadPaymentSettings;
use App\Http\Controllers\Api\Settings\ReadSetting;
use App\Http\Controllers\Api\Settings\ReadSettingNeighbors;
use App\Http\Controllers\Api\Settings\RemoveOrganizationLogo;
use App\Http\Controllers\Api\Settings\SetOrganizationLogo;
use App\Http\Controllers\Api\Settings\SetSetting;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/settings', [ListSettings::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/settings/{settingKey}', [ReadSetting::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/settings/{settingKey}/neighbors', [ReadSettingNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'setting'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/settings/{settingKey}', [SetSetting::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::KeyedSetting),
    RequireIfMatch::of('settingKey'),
]);
Route::patch('/settings/{settingKey}', [ChangeSetting::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotStructured),
    RequireIfMatch::of('settingKey'),
]);
Route::delete('/settings/{settingKey}', [ClearSetting::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::KeyedSetting),
    RequireIfMatch::of('settingKey'),
]);
// The payment settings page's one read: the matrix and the refunds of imported payments (PAY-4, ADM-18).
Route::get('/paymentSettings', [ReadPaymentSettings::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'setting'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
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
    SetResponseStatus::using(204),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
