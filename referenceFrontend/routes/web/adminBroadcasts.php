<?php

/*
 * The admin screens of broadcasts (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8), under /admin/broadcasts behind the
 * sign-in door: the list, the form that makes or changes one, a broadcast's page with its preview, its tests,
 * the window that sends it, its cancel and its delete. Whether the person may use them is the API's
 * answer. The send asks for a recent reauthentication, and its form is sent again after it.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Broadcasts\CancelBroadcastSend;
use App\Http\Controllers\Admin\Broadcasts\ListBroadcasts;
use App\Http\Controllers\Admin\Broadcasts\PreviewBroadcast;
use App\Http\Controllers\Admin\Broadcasts\RemoveBroadcast;
use App\Http\Controllers\Admin\Broadcasts\SaveBroadcast;
use App\Http\Controllers\Admin\Broadcasts\SendBroadcast;
use App\Http\Controllers\Admin\Broadcasts\SendBroadcastTest;
use App\Http\Controllers\Admin\Broadcasts\ShowBroadcast;
use App\Http\Controllers\Admin\Broadcasts\ShowBroadcastForm;
use App\Http\Controllers\Admin\Broadcasts\ShowSendBroadcast;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/broadcasts')->middleware(RequireSignIn::ALIAS)->name('admin.broadcasts.')->group(function () use ($id): void {
    Route::get('/', ListBroadcasts::class)->name('index');
    Route::get('/new', ShowBroadcastForm::class)->name('create');
    Route::post('/', SaveBroadcast::class)->name('store');
    Route::get('/{broadcastId}', ShowBroadcast::class)->where('broadcastId', $id)->name('show');
    Route::get('/{broadcastId}/edit', ShowBroadcastForm::class)->where('broadcastId', $id)->name('edit');
    Route::patch('/{broadcastId}', SaveBroadcast::class)->where('broadcastId', $id)->name('change');
    Route::delete('/{broadcastId}', RemoveBroadcast::class)->where('broadcastId', $id)->name('remove');
    Route::post('/{broadcastId}/previews', PreviewBroadcast::class)->where('broadcastId', $id)->name('preview');
    Route::post('/{broadcastId}/tests', SendBroadcastTest::class)->where('broadcastId', $id)->name('test');
    Route::get('/{broadcastId}/send', ShowSendBroadcast::class)->where('broadcastId', $id)->name('send');
    Route::put('/{broadcastId}/send', SendBroadcast::class)->where('broadcastId', $id)->name('order');
    Route::delete('/{broadcastId}/send', CancelBroadcastSend::class)->where('broadcastId', $id)->name('cancel');
});
