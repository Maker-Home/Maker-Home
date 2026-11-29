<?php

/*
 * The admin screens for the system's settings (docs/design.md OPS-9, OPS-16, R133): the list, and one
 * setting's page, which is its form, saved at its own address and put back to its default there, and made a
 * secret one word under it. A setting's key is one segment of the path, matched by its shape, and no other
 * route stands beside it under /admin/settings, so no word of the path can be taken for a key. Under /admin, behind the sign-in door; the
 * menu entry and the list are App\Providers\AdminSettingsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Settings\ChangeSetting;
use App\Http\Controllers\Admin\Settings\ClearSetting;
use App\Http\Controllers\Admin\Settings\ListSettings;
use App\Http\Controllers\Admin\Settings\MakeSettingSecret;
use App\Http\Controllers\Admin\Settings\ShowSetting;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/settings')->middleware(RequireSignIn::ALIAS)->name('admin.settings')->group(function (): void {
    $settingKey = '[a-z][A-Za-z0-9]*(\.[a-z][A-Za-z0-9]*)*';
    Route::get('/', ListSettings::class);
    Route::get('/{settingKey}', ShowSetting::class)->where('settingKey', $settingKey)->name('.show');
    Route::patch('/{settingKey}', ChangeSetting::class)->where('settingKey', $settingKey)->name('.change');
    Route::delete('/{settingKey}', ClearSetting::class)->where('settingKey', $settingKey)->name('.clear');
    Route::post('/{settingKey}/secret', MakeSettingSecret::class)->where('settingKey', $settingKey)->name('.secret');
});
