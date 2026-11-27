<?php

/*
 * The admin screens for plugins (docs/design.md ADM-4, INT-2 to INT-6, INT-11, INT-15), under
 * /admin/plugins behind the sign-in door. Whether the person may use them is the API's answer.
 * A form that changes a setting or the state is offered to send again after a reauthentication.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
use App\Http\Controllers\Admin\Plugins\DisablePlugin;
use App\Http\Controllers\Admin\Plugins\EnablePlugin;
use App\Http\Controllers\Admin\Plugins\ShowPlugin;
use App\Http\Controllers\Admin\Plugins\ShowPlugins;
use App\Http\Controllers\Admin\Plugins\ShowPluginSettingsForm;
use App\Http\Controllers\Admin\Plugins\TestPlugin;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/plugins')->middleware(RequireSignIn::ALIAS)->name('admin.plugins')->group(function (): void {
    Route::get('/', ShowPlugins::class)->name('');
    Route::get('/{pluginId}', ShowPlugin::class)->name('.show');
    Route::get('/{pluginId}/settings/edit', ShowPluginSettingsForm::class)->name('.settings.edit');
    Route::patch('/{pluginId}/settings', ChangePluginSettings::class)->name('.settings');
    Route::post('/{pluginId}/enable', EnablePlugin::class)->name('.enable');
    Route::post('/{pluginId}/disable', DisablePlugin::class)->name('.disable');
    Route::post('/{pluginId}/tests', TestPlugin::class)->name('.test');
});
