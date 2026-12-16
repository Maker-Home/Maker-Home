<?php

/*
 * The admin screens of broadcasts (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8), under /admin/broadcasts behind the
 * sign-in door: the list; New broadcast, a page that is its form, and its Create; a broadcast's page, which is
 * its form while it is a draft, and its Save; its preview, its tests, the window that sends it, its cancel and
 * its delete. Whether the person may use them is the API's answer. The send asks for a recent
 * reauthentication: the window's form is sent to the window's own address, so the dialog is drawn over the
 * window, and its answer sends the form again.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Broadcasts\CancelBroadcastSend;
use App\Http\Controllers\Admin\Broadcasts\ChangeBroadcast;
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
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/broadcasts')->middleware(RequireSignIn::ALIAS)->name('admin.broadcasts.')->group(function () use ($id): void {
    Route::get('/', ListBroadcasts::class)->name('index');
    Route::get('/new', ShowBroadcastForm::class)->name('create');
    Route::post('/', SaveBroadcast::class)->name('store');
    Route::get('/{broadcastId}', ShowBroadcast::class)->where('broadcastId', $id)->name('show');
    Route::patch('/{broadcastId}', ChangeBroadcast::class)->where('broadcastId', $id)->name('change');
    Route::delete('/{broadcastId}', RemoveBroadcast::class)->where('broadcastId', $id)->name('remove');
    Route::post('/{broadcastId}/previews', PreviewBroadcast::class)->where('broadcastId', $id)->name('preview');
    Route::post('/{broadcastId}/tests', SendBroadcastTest::class)->where('broadcastId', $id)->name('test');
    Route::get('/{broadcastId}/send', ShowSendBroadcast::class)->where('broadcastId', $id)->name('send');
    Route::put('/{broadcastId}/send', SendBroadcast::class)->where('broadcastId', $id)->name('order');
    Route::delete('/{broadcastId}/send', CancelBroadcastSend::class)->where('broadcastId', $id)->name('cancel');
});
