<?php

/*
 * The admin screens' queues (docs/design.md QUE-1, QUE-2): a queue's items, and taking, letting go of
 * and adding a note to one. The list of the person's queues is the admin home.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Queues\AddQueueItemNote;
use App\Http\Controllers\Admin\Queues\ReleaseQueueItem;
use App\Http\Controllers\Admin\Queues\ShowQueue;
use App\Http\Controllers\Admin\Queues\TakeQueueItem;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/queues')->middleware(RequireSignIn::ALIAS)->name('admin.queues.')->group(function (): void {
    Route::get('/{queueKey}', ShowQueue::class)->name('show');
    Route::post('/{queueKey}/items/{queueItemId}/take', TakeQueueItem::class)->name('take');
    Route::post('/{queueKey}/items/{queueItemId}/release', ReleaseQueueItem::class)->name('release');
    Route::post('/{queueKey}/items/{queueItemId}/notes', AddQueueItemNote::class)->name('note');
});
