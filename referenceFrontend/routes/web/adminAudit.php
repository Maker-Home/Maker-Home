<?php

/*
 * The admin screen for the audit trail (AUD-7), under /admin, behind the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Audit\ListAuditEntries;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::get('/admin/audit', ListAuditEntries::class)->middleware(RequireSignIn::ALIAS)->name('admin.audit');
