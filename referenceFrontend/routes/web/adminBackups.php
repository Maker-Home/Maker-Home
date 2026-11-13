<?php

/*
 * The admin screen for the system's status and its backups (docs/design.md OPS-4, OPS-36). Under
 * /admin, behind the sign-in door; the menu entry is App\Providers\AdminBackupsServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Backups\ShowBackups;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/backups', ShowBackups::class)->middleware(RequireSignIn::ALIAS)->name('admin.backups');
