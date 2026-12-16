<?php

/*
 * The admin's Plugin interfaces page (docs/design.md INT-19): the server's plugin interfaces, read from the
 * server, for someone writing a plugin. App\Providers\AdminPluginInterfacesServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\PluginInterfaces\ShowPluginInterfaces;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/plugin-interfaces')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/', ShowPluginInterfaces::class)->name('pluginInterfaces');
});
