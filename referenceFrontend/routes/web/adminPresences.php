<?php

/*
 * The admin's Who's here page (HW-10, SEC-67): everyone in the building, as the server answers it.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Presences\ListPresences;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/presences', ListPresences::class)->middleware(RequireSignIn::ALIAS)->name('admin.presences');
