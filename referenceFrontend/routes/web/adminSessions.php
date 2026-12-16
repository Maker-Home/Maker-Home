<?php

/*
 * The admin screens for sessions (docs/design.md ADM-1, W-39, W-54, EVT-8, EVT-15): the list of every
 * session, drafts and private ones among them; one session's page, which is its form, led by what its state
 * takes, its times, place and how it repeats among its fields; and the page that makes a session, drawn by
 * the same view, after its first step, the pick of its program. Publishing and canceling are "are you sure" boxes on the session's page. Where a session is posted: the posting defaults, a page of its own over the list, and the
 * form that marks a listing posted by hand, over the session's page (EVT-38). A canceled session, which offers no
 * Edit, has its picture removed from its page (EVT-1).
 * App\Providers\SessionsAdminServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Sessions\CancelSession;
use App\Http\Controllers\Admin\Sessions\ChangeSession;
use App\Http\Controllers\Admin\Sessions\CreateSession;
use App\Http\Controllers\Admin\Sessions\Listings\MarkListing;
use App\Http\Controllers\Admin\Sessions\Listings\SetListingDefaults;
use App\Http\Controllers\Admin\Sessions\Listings\ShowListingDefaults;
use App\Http\Controllers\Admin\Sessions\Listings\ShowMarkListing;
use App\Http\Controllers\Admin\Sessions\ListSessions;
use App\Http\Controllers\Admin\Sessions\PickSessionProgram;
use App\Http\Controllers\Admin\Sessions\PublishSession;
use App\Http\Controllers\Admin\Sessions\ShowNewSession;
use App\Http\Controllers\Admin\Sessions\ShowSession;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/sessions')->middleware(RequireSignIn::ALIAS)->name('admin.sessions.')->group(function () use ($id): void {
    Route::get('/', ListSessions::class)->name('index');
    Route::get('/new', ShowNewSession::class)->name('new');
    Route::post('/new', PickSessionProgram::class)->name('pick');
    Route::post('/', CreateSession::class)->name('create');
    Route::get('/{sessionId}', ShowSession::class)->where('sessionId', $id)->name('show');
    Route::patch('/{sessionId}', ChangeSession::class)->where('sessionId', $id)->name('change');
    Route::post('/{sessionId}/publication', PublishSession::class)->where('sessionId', $id)->name('publish');
    Route::post('/{sessionId}/cancellation', CancelSession::class)->where('sessionId', $id)->name('cancel');
    Route::get('/posting-defaults', ShowListingDefaults::class)->name('postingDefaults');
    Route::put('/posting-defaults', SetListingDefaults::class)->name('setPostingDefaults');
    Route::get('/{sessionId}/listings/{publisherId}/posting', ShowMarkListing::class)->where(['sessionId' => $id, 'publisherId' => $id])->name('listings.mark');
    Route::put('/{sessionId}/listings/{publisherId}/posting', MarkListing::class)->where(['sessionId' => $id, 'publisherId' => $id])->name('listings.markPosted');
});
