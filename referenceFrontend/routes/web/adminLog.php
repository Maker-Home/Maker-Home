<?php

/*
 * The admin screen for the stored log (LOG-4), under /admin, behind the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Log\ListLogEntries;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/log', ListLogEntries::class)->middleware(RequireSignIn::ALIAS)->name('admin.log');
