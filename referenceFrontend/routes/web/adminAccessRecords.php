<?php

/*
 * The admin screen for the access record (docs/design.md ACC-13, SEC-8). Under /admin, behind the
 * sign-in door; the menu entry is App\Providers\AdminAccessRecordsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\AccessRecords\ListAccessRecords;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/access-records', ListAccessRecords::class)->middleware(RequireSignIn::ALIAS)->name('admin.accessRecords');
