<?php

/*
 * The admin screens' queues (docs/design.md QUE-1, QUE-2, QUE-3, QUE-4): a queue's items, and assigning,
 * unassigning, resolving one, and its notes with adding one; one item of the security events queue read; every queue's
 * settings listed, and one queue's settings read and changed. The list of the queues the person works is
 * the admin home.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Queues\AddQueueItemNote;
use App\Http\Controllers\Admin\Queues\ChangeQueue;
use App\Http\Controllers\Admin\Queues\ClearQueueItemAssignee;
use App\Http\Controllers\Admin\Queues\FindQueueItemAssignee;
use App\Http\Controllers\Admin\Queues\ListQueueSettings;
use App\Http\Controllers\Admin\Queues\ResolveQueueItem;
use App\Http\Controllers\Admin\Queues\SetQueueItemAssignee;
use App\Http\Controllers\Admin\Queues\ShowQueue;
use App\Http\Controllers\Admin\Queues\ShowQueueItemNotes;
use App\Http\Controllers\Admin\Queues\ShowQueueSettings;
use App\Http\Controllers\Admin\Queues\ShowSecurityEvent;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/queues')->middleware(RequireSignIn::ALIAS)->name('admin.queues.')->group(function (): void {
    Route::get('/', ListQueueSettings::class)->name('index');
    Route::get('/securityEvents/events/{securityEventId}', ShowSecurityEvent::class)->where('securityEventId', '[A-Za-z0-9]{22,64}')->name('securityEvent');
    Route::get('/{queueKey}', ShowQueue::class)->name('show');
    Route::get('/{queueKey}/settings', ShowQueueSettings::class)->name('settings');
    Route::post('/{queueKey}/settings', ChangeQueue::class)->name('change');
    Route::get('/{queueKey}/items/{queueItemId}/assignee', FindQueueItemAssignee::class)->name('findAssignee');
    Route::post('/{queueKey}/items/{queueItemId}/assignee', SetQueueItemAssignee::class)->name('assign');
    Route::post('/{queueKey}/items/{queueItemId}/unassign', ClearQueueItemAssignee::class)->name('unassign');
    Route::post('/{queueKey}/items/{queueItemId}/resolve', ResolveQueueItem::class)->name('resolve');
    Route::get('/{queueKey}/items/{queueItemId}/notes', ShowQueueItemNotes::class)->name('notes');
    Route::post('/{queueKey}/items/{queueItemId}/notes', AddQueueItemNote::class)->name('note');
});
