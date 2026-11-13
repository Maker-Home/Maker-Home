<?php

/*
 * The admin screen for the stored log (docs/design.md LOG-4). Under /admin, behind the sign-in door;
 * the menu entry is App\Providers\AdminLogServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Log\ListLogEntries;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/log', ListLogEntries::class)->middleware(RequireSignIn::ALIAS)->name('admin.log');
