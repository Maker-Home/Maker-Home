<?php

/*
 * The old address of the calendar's own page (App\Http\Controllers\Events\RedirectToHome): the home has
 * the calendar at its centre, so this address leads to the home, keeping what it asked of the calendar.
 */

declare(strict_types=1);

use App\Http\Controllers\Events\RedirectToHome;
use Illuminate\Support\Facades\Route;

Route::get('/sessions', RedirectToHome::class)->name('events');
