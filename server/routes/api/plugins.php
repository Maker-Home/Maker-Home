<?php

/*
 * The operations of the plugins tag (INT-2, INT-4, INT-6, INT-11, INT-12, INT-15, INT-17, ADM-4, ADM-1):
 * the installed plugins, each one's page and its place in their list, a section of its page, its settings,
 * its state, its test, its faults and the actions it offers on its page. The list and a plugin's page ask
 * the permission to open them, and each section of a page asks its own besides, in the answer.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Plugins\ChangePluginSettings;
use App\Http\Controllers\Api\Plugins\ConnectPlugin;
use App\Http\Controllers\Api\Plugins\DisablePlugin;
use App\Http\Controllers\Api\Plugins\DisconnectPlugin;
use App\Http\Controllers\Api\Plugins\EnablePlugin;
use App\Http\Controllers\Api\Plugins\FinishPluginConnection;
use App\Http\Controllers\Api\Plugins\InvokePluginAction;
use App\Http\Controllers\Api\Plugins\ListPluginFaults;
use App\Http\Controllers\Api\Plugins\ListPlugins;
use App\Http\Controllers\Api\Plugins\ListPluginSettingChoices;
use App\Http\Controllers\Api\Plugins\ReadPlugin;
use App\Http\Controllers\Api\Plugins\ReadPluginNeighbors;
use App\Http\Controllers\Api\Plugins\ReadPluginSection;
use App\Http\Controllers\Api\Plugins\TestPlugin;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/plugins', [ListPlugins::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('system.pluginSetting.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/plugins/{pluginId}', [ReadPlugin::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('system.pluginSetting.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/plugins/{pluginId}/neighbors', [ReadPluginNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'plugin'), AlsoAsks::using('system.pluginSetting.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/plugins/{pluginId}/settings', [ChangePluginSettings::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'pluginSetting'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AddressRefused),
    RequireIfMatch::of('pluginId'),
]);
Route::post('/plugins/{pluginId}/enable', [EnablePlugin::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InterfaceVersionMismatch, RefusalCode::RealSystemInDevelopment, RefusalCode::SettingsNeeded),
    RequireIfMatch::of('pluginId'),
]);
Route::post('/plugins/{pluginId}/disable', [DisablePlugin::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::StillDependedOn),
    RequireIfMatch::of('pluginId'),
]);
Route::post('/plugins/{pluginId}/test', [TestPlugin::class, '__invoke'])->middleware([
    // Whoever may turn a plugin on may run its test.
    CheckPermission::byPath(action: 'enable'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AddressRefused),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/plugins/{pluginId}/faults', [ListPluginFaults::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'pluginFault'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/plugins/{pluginId}/connect', [ConnectPlugin::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::SettingsNeeded),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/plugins/{pluginId}/finishConnection', [FinishPluginConnection::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'connect'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ConnectionStateRefused),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/plugins/{pluginId}/disconnect', [DisconnectPlugin::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'connect'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('pluginId'),
]);
Route::get('/plugins/{pluginId}/settingChoices', [ListPluginSettingChoices::class, '__invoke'])->middleware([
    // Its lists read the company's own, its customers' and vendors' names among them: whoever may connect the plugin reads them.
    CheckPermission::byPath(resource: 'plugin', action: 'connect'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/plugins/{pluginId}/sections/{sectionKey}', [ReadPluginSection::class, '__invoke'])->middleware([
    // A section of the plugin's page: whoever may read the plugin reads it, under the section's own permission besides.
    CheckPermission::byPath(resource: 'plugin'), AlsoAsks::using('system.pluginSetting.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/plugins/{pluginId}/invoke', [InvokePluginAction::class, '__invoke'])->middleware([
    CheckPermission::byPath(), AlsoAsks::using('system.pluginSetting.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::InvalidArgument, RefusalCode::ActionRefused, RefusalCode::AddressRefused),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
