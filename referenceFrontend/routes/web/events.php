<?php

/*
 * The calendar of classes and events (App\Http\Controllers\Events\ShowCalendar): a page anyone may open,
 * in the public layout for a visitor and in the member's for a person signed in. One event's own page
 * waits for the operations that answer events, and is a route of this file when they exist.
 */

declare(strict_types=1);

use App\Http\Controllers\Events\ShowCalendar;
use Illuminate\Support\Facades\Route;

Route::get('/events', ShowCalendar::class)->name('events');
