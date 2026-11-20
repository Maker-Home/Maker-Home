<?php

/*
 * The admin screens for events (docs/design.md ADM-1, W-39, W-54, EVT-8, EVT-15): the list of every
 * event, drafts and private ones among them; one event's page, led by what its state takes; and the forms
 * that make an event, change its facts, give it its times and place or move it, and repeat it, each a
 * page of its own that also opens in a modal. Publishing and canceling are "are you sure" boxes on the
 * event's page. Where an event is posted: the posting defaults, a page of its own over the list, and the
 * form that marks a listing posted by hand, over the event's page (EVT-38).
 * App\Providers\EventsAdminServiceProvider adds the menu entry.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Events\CancelEvent;
use App\Http\Controllers\Admin\Events\ChangeEvent;
use App\Http\Controllers\Admin\Events\CreateEvent;
use App\Http\Controllers\Admin\Events\ListEvents;
use App\Http\Controllers\Admin\Events\Listings\MarkListing;
use App\Http\Controllers\Admin\Events\Listings\SetListingDefaults;
use App\Http\Controllers\Admin\Events\Listings\ShowListingDefaults;
use App\Http\Controllers\Admin\Events\Listings\ShowMarkListing;
use App\Http\Controllers\Admin\Events\PublishEvent;
use App\Http\Controllers\Admin\Events\RepeatEvent;
use App\Http\Controllers\Admin\Events\ReviewRepeat;
use App\Http\Controllers\Admin\Events\SetEventMeetings;
use App\Http\Controllers\Admin\Events\ShowChangeEvent;
use App\Http\Controllers\Admin\Events\ShowEvent;
use App\Http\Controllers\Admin\Events\ShowEventMeetings;
use App\Http\Controllers\Admin\Events\ShowNewEvent;
use App\Http\Controllers\Admin\Events\ShowRepeatEvent;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/events')->middleware(RequireSignIn::ALIAS)->name('admin.events.')->group(function () use ($id): void {
    Route::get('/', ListEvents::class)->name('index');
    Route::get('/new', ShowNewEvent::class)->name('new');
    Route::post('/', CreateEvent::class)->name('create');
    Route::get('/{eventId}', ShowEvent::class)->where('eventId', $id)->name('show');
    Route::get('/{eventId}/edit', ShowChangeEvent::class)->where('eventId', $id)->name('edit');
    Route::patch('/{eventId}', ChangeEvent::class)->where('eventId', $id)->name('change');
    Route::get('/{eventId}/meetings', ShowEventMeetings::class)->where('eventId', $id)->name('meetings');
    Route::put('/{eventId}/meetings', SetEventMeetings::class)->where('eventId', $id)->name('setMeetings');
    Route::post('/{eventId}/publication', PublishEvent::class)->where('eventId', $id)->name('publish');
    Route::post('/{eventId}/cancellation', CancelEvent::class)->where('eventId', $id)->name('cancel');
    Route::get('/{eventId}/repeats/new', ShowRepeatEvent::class)->where('eventId', $id)->name('repeat');
    Route::post('/{eventId}/repeats/review', ReviewRepeat::class)->where('eventId', $id)->name('reviewRepeat');
    Route::post('/{eventId}/repeats', RepeatEvent::class)->where('eventId', $id)->name('makeRepeats');
    Route::get('/postingDefaults', ShowListingDefaults::class)->name('postingDefaults');
    Route::put('/postingDefaults', SetListingDefaults::class)->name('setPostingDefaults');
    Route::get('/{eventId}/listings/{publisherId}/posting', ShowMarkListing::class)->where(['eventId' => $id, 'publisherId' => $id])->name('listings.mark');
    Route::put('/{eventId}/listings/{publisherId}/posting', MarkListing::class)->where(['eventId' => $id, 'publisherId' => $id])->name('listings.markPosted');
});
