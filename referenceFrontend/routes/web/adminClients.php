<?php

/*
 * The admin screens for clients (docs/design.md API-14, API-17, D185): the clients, registering one with
 * its secret shown once, one client's page, which is its form, and removing one.
 * App\Providers\AdminClientsServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Clients\ChangeClient;
use App\Http\Controllers\Admin\Clients\ListClients;
use App\Http\Controllers\Admin\Clients\RegisterClient;
use App\Http\Controllers\Admin\Clients\RemoveClient;
use App\Http\Controllers\Admin\Clients\ShowClient;
use App\Http\Controllers\Admin\Clients\ShowNewClient;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/clients')->middleware(RequireSignIn::ALIAS)->name('admin.clients.')->group(function () use ($id): void {
    Route::get('/', ListClients::class)->name('index');
    Route::get('/new', ShowNewClient::class)->name('new');
    Route::post('/', RegisterClient::class)->name('register');
    Route::get('/{clientId}', ShowClient::class)->where('clientId', $id)->name('show');
    Route::patch('/{clientId}', ChangeClient::class)->where('clientId', $id)->name('change');
    Route::delete('/{clientId}', RemoveClient::class)->where('clientId', $id)->name('remove');
});
