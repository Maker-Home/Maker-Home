<?php

/*
 * An instructor's request to move or cancel a class, on the admin's side (docs/design.md EVT-11, QUE-3):
 * the request's page, with Approve, and the form that declines it with its reason, which is a page of its
 * own that also opens in a modal. An event's page links a request that waits, and so does an item of the
 * queue "Requests from instructors".
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\ApproveChangeRequest;
use App\Http\Controllers\Admin\Events\DeclineChangeRequest;
use App\Http\Controllers\Admin\Events\ShowChangeRequest;
use App\Http\Controllers\Admin\Events\ShowDeclineChangeRequest;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$ids = ['eventId' => '[A-Za-z0-9]{22,64}', 'eventChangeRequestId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('admin/events/{eventId}/changeRequests/{eventChangeRequestId}')->middleware(RequireSignIn::ALIAS)->name('admin.events.changeRequests.')->group(function () use ($ids): void {
    Route::get('/', ShowChangeRequest::class)->where($ids)->name('show');
    Route::post('/approval', ApproveChangeRequest::class)->where($ids)->name('approve');
    Route::get('/decline', ShowDeclineChangeRequest::class)->where($ids)->name('decline');
    Route::post('/decline', DeclineChangeRequest::class)->where($ids)->name('decline.send');
});
