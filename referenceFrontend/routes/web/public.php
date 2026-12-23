<?php

/*
 * The public face: pages anyone may open, in the public layout (POR-17). Each part's public pages are a
 * route file of their own beside this one.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\ShowHome;
use Illuminate\Support\Facades\Route;

Route::get('/', ShowHome::class)->name('public.home');
