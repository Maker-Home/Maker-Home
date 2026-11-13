<?php

/*
 * The member portal: a signed-in person's own pages, made for a phone first (docs/design.md section 12).
 * Every route under /portal passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\ShowHome;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function (): void {
    Route::get('/', ShowHome::class)->name('home');
});
