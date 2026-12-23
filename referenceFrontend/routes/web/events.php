<?php

/*
 * The calendar's address, which leads to the home, where the calendar stands at the centre, keeping what
 * it asked of the calendar (POR-20).
 */

declare(strict_types=1);

use App\Http\Controllers\Events\RedirectToHome;
use Illuminate\Support\Facades\Route;

Route::get('/sessions', RedirectToHome::class)->name('events');
