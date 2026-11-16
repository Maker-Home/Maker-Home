<?php

/*
 * The admin screens for the system's settings (docs/design.md OPS-9, OPS-16, R133): the list, one
 * setting, the two ways to change it and the way to put it back to its default. Under /admin, behind the sign-in door; the menu entry and the actions that
 * wait for a reauthentication are App\Providers\AdminSettingsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Settings\ChangeSetting;
use App\Http\Controllers\Admin\Settings\ClearSetting;
use App\Http\Controllers\Admin\Settings\ListSettings;
use App\Http\Controllers\Admin\Settings\SetSetting;
use App\Http\Controllers\Admin\Settings\ShowSetting;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/settings')->middleware(RequireSignIn::ALIAS)->name('admin.settings')->group(function (): void {
    $settingKey = '[a-z][A-Za-z0-9]*(\.[a-z][A-Za-z0-9]*)*';
    Route::get('/', ListSettings::class);
    Route::get('/{settingKey}', ShowSetting::class)->where('settingKey', $settingKey)->name('.show');
    Route::post('/{settingKey}', SetSetting::class)->where('settingKey', $settingKey)->name('.set');
    Route::post('/{settingKey}/patch', ChangeSetting::class)->where('settingKey', $settingKey)->name('.patch');
    Route::post('/{settingKey}/unset', ClearSetting::class)->where('settingKey', $settingKey)->name('.unset');
});
