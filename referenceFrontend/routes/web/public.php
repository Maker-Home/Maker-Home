<?php

/*
 * The public face: pages anyone may open, in the public layout. A public page of a later package goes
 * in a route file of its own beside this one.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\ShowHome;
use Illuminate\Support\Facades\Route;

Route::get('/', ShowHome::class)->name('public.home');
