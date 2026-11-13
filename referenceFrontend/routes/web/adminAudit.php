<?php

/*
 * The admin screen for the audit trail (docs/design.md AUD-7, AUD-2). Under /admin, behind the sign-in
 * door; the menu entry is App\Providers\AdminAuditServiceProvider's.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Audit\ListAuditEntries;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/audit', ListAuditEntries::class)->middleware(RequireSignIn::ALIAS)->name('admin.audit');
