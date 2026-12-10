<?php

/*
 * The admin screens for plugins (docs/design.md ADM-4, INT-2 to INT-6, INT-11, INT-15), under
 * /admin/plugins behind the sign-in door. Whether the person may use them is the API's answer.
 * A plugin's page is its form: its settings are sent to the page's own address. Its state and its
 * test are presses of their own. A plugin that connects by OAuth has Connect, the step that links to its
 * company, the page its company sends the admin back to, and Disconnect (INT-17). A setting picked from the
 * plugin's own list is searched at its choices. A form that changes a setting or the state is offered to
 * send again after a reauthentication.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;
use App\Http\Controllers\Admin\Plugins\ConnectPlugin;
use App\Http\Controllers\Admin\Plugins\DisablePlugin;
use App\Http\Controllers\Admin\Plugins\DisconnectPlugin;
use App\Http\Controllers\Admin\Plugins\EnablePlugin;
use App\Http\Controllers\Admin\Plugins\FinishPluginConnection;
use App\Http\Controllers\Admin\Plugins\SearchPluginChoices;
use App\Http\Controllers\Admin\Plugins\ShowPlugin;
use App\Http\Controllers\Admin\Plugins\ShowPluginConnecting;
use App\Http\Controllers\Admin\Plugins\ShowPlugins;
use App\Http\Controllers\Admin\Plugins\TestPlugin;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/plugins')->middleware(RequireSignIn::ALIAS)->name('admin.plugins')->group(function (): void {
    Route::get('/', ShowPlugins::class)->name('');
    Route::get('/{pluginId}', ShowPlugin::class)->name('.show');
    Route::patch('/{pluginId}', ChangePluginSettings::class)->name('.change');
    Route::post('/{pluginId}/enable', EnablePlugin::class)->name('.enable');
    Route::post('/{pluginId}/disable', DisablePlugin::class)->name('.disable');
    Route::post('/{pluginId}/tests', TestPlugin::class)->name('.test');
    Route::post('/{pluginId}/connect', ConnectPlugin::class)->name('.connect');
    Route::get('/{pluginId}/connect', ShowPluginConnecting::class)->name('.connecting');
    Route::get('/{pluginId}/connection', FinishPluginConnection::class)->name('.connection');
    Route::post('/{pluginId}/disconnect', DisconnectPlugin::class)->name('.disconnect');
    // PATCH as well: with script off a picker's Search sends the plugin's whole form here, as the form's PATCH.
    Route::match(['GET', 'POST', 'PATCH'], '/{pluginId}/choices', SearchPluginChoices::class)->name('.choices');
});
