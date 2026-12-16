<?php

/*
 * An instructor's request to move or cancel a class, on the admin's side (docs/design.md EVT-11, QUE-3):
 * the request's page, with Approve, and the form that declines it with its reason, which is a page of its
 * own that also opens in a modal. A session's page links a request that waits, and so does an item of the
 * list "Requests from instructors".
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Sessions\ApproveChangeRequest;
use App\Http\Controllers\Admin\Sessions\DeclineChangeRequest;
use App\Http\Controllers\Admin\Sessions\ShowChangeRequest;
use App\Http\Controllers\Admin\Sessions\ShowDeclineChangeRequest;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$ids = ['sessionId' => Ids::PATTERN, 'sessionChangeRequestId' => Ids::PATTERN];

Route::prefix('admin/sessions/{sessionId}/change-requests/{sessionChangeRequestId}')->middleware(RequireSignIn::ALIAS)->name('admin.sessions.changeRequests.')->group(function () use ($ids): void {
    Route::get('/', ShowChangeRequest::class)->where($ids)->name('show');
    Route::post('/approval', ApproveChangeRequest::class)->where($ids)->name('approve');
    Route::get('/decline', ShowDeclineChangeRequest::class)->where($ids)->name('decline');
    Route::post('/decline', DeclineChangeRequest::class)->where($ids)->name('decline.send');
});
