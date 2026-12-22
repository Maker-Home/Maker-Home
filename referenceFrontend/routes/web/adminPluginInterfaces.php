<?php

/*
 * The admin's Plugin interfaces pages (docs/design.md INT-19): the index of the server's plugin interfaces,
 * read from the server, for someone writing a plugin, and a page for each interface by its id.
 * App\Providers\AdminPluginInterfacesServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\PluginInterfaces\ListPluginInterfaces;
use App\Http\Controllers\Admin\PluginInterfaces\ShowPluginInterface;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/plugin-interfaces')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/', ListPluginInterfaces::class)->name('pluginInterfaces');
    Route::get('/{pluginInterfaceId}', ShowPluginInterface::class)->where('pluginInterfaceId', '[a-z][A-Za-z0-9]{0,99}')->name('pluginInterfaces.show');
});
