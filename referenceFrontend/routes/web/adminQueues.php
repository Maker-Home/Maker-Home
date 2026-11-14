<?php

/*
 * The admin screens' queues (docs/design.md QUE-1, QUE-2, QUE-3, QUE-4): a queue's items, and taking,
 * letting go of and adding a note to one; one item of the security events queue read; every queue's
 * settings listed, and one queue's settings read and changed. The list of the queues the person works is
 * the admin home.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Queues\AddQueueItemNote;
use App\Http\Controllers\Admin\Queues\ChangeQueue;
use App\Http\Controllers\Admin\Queues\ListQueueSettings;
use App\Http\Controllers\Admin\Queues\ReleaseQueueItem;
use App\Http\Controllers\Admin\Queues\ShowQueue;
use App\Http\Controllers\Admin\Queues\ShowQueueSettings;
use App\Http\Controllers\Admin\Queues\ShowSecurityEvent;
use App\Http\Controllers\Admin\Queues\TakeQueueItem;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/queues')->middleware(RequireSignIn::ALIAS)->name('admin.queues.')->group(function (): void {
    Route::get('/', ListQueueSettings::class)->name('index');
    Route::get('/securityEvents/events/{securityEventId}', ShowSecurityEvent::class)->where('securityEventId', '[A-Za-z0-9]{22,64}')->name('securityEvent');
    Route::get('/{queueKey}', ShowQueue::class)->name('show');
    Route::get('/{queueKey}/settings', ShowQueueSettings::class)->name('settings');
    Route::post('/{queueKey}/settings', ChangeQueue::class)->name('change');
    Route::post('/{queueKey}/items/{queueItemId}/take', TakeQueueItem::class)->name('take');
    Route::post('/{queueKey}/items/{queueItemId}/release', ReleaseQueueItem::class)->name('release');
    Route::post('/{queueKey}/items/{queueItemId}/notes', AddQueueItemNote::class)->name('note');
});
