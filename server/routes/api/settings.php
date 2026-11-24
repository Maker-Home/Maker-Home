<?php

/*
 * The operations of the settings tag (docs/design.md OPS-9, OPS-16, SEC-4, R133): the system settings,
 * read, changed and put back to their defaults, and the payment settings as their page reads them (PAY-4,
 * ADM-18), which asks a setting's view. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Settings\ChangeSetting;
use App\Http\Controllers\Api\Settings\ClearSetting;
use App\Http\Controllers\Api\Settings\ListSettings;
use App\Http\Controllers\Api\Settings\ReadPaymentSettings;
use App\Http\Controllers\Api\Settings\ReadSetting;
use App\Http\Controllers\Api\Settings\SetSetting;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/settings', [ListSettings::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSettingView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/settings/{settingKey}', [ReadSetting::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSettingView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/settings/{settingKey}', [SetSetting::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSettingManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::KeyedSetting),
    RequireIfMatch::of('settingKey'),
]);
Route::patch('/settings/{settingKey}', [ChangeSetting::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSettingManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::NotStructured),
    RequireIfMatch::of('settingKey'),
]);
Route::delete('/settings/{settingKey}', [ClearSetting::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSettingManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::KeyedSetting),
    RequireIfMatch::of('settingKey'),
]);
// The payment settings page's one read: the matrix and the refunds of imported payments (PAY-4, ADM-18).
Route::get('/paymentSettings', [ReadPaymentSettings::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSettingView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
