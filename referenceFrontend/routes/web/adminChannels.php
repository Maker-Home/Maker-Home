<?php

/*
 * The admin pages of automatic channels (docs/design.md SLK-4): the Channels page, the form that makes a
 * channel automatic, and deleting one. App\Providers\AdminChannelsServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Channels\AddChannel;
use App\Http\Controllers\Admin\Channels\DeleteChannel;
use App\Http\Controllers\Admin\Channels\ListChannels;
use App\Http\Controllers\Admin\Channels\ShowChannelForm;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/channels')->middleware(RequireSignIn::ALIAS)->name('admin.channels.')->group(function (): void {
    Route::get('/', ListChannels::class)->name('index');
    Route::get('/new', ShowChannelForm::class)->name('new');
    Route::post('/', AddChannel::class)->name('add');
    Route::delete('/{automaticChannelId}', DeleteChannel::class)->where('automaticChannelId', '[A-Za-z0-9]{22,64}')->name('delete');
});
