<?php

/*
 * One event's own page (App\Http\Controllers\Public\Events\ShowEvent): a page anyone may open, which a
 * line of the calendar opens over the calendar, in the public layout for a visitor and in the member's
 * for a person signed in. An address whose last part cannot be an event's id is no page at all.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Events\ShowEvent;
use Illuminate\Support\Facades\Route;

Route::get('/events/{eventId}', ShowEvent::class)->where('eventId', '[A-Za-z0-9]{22,64}')->name('events.event');
