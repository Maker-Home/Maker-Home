<?php

/*
 * The admin screens' home, which lists the person's task lists (App\Http\Controllers\Admin\Home\ShowHome).
 * Every admin screen is under /admin and passes the sign-in door; each package's screens are a route
 * file of their own beside this one, with the same prefix and door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Home\ShowHome;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/', ShowHome::class)->name('home');
});
