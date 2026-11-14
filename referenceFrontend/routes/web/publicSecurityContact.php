<?php

/*
 * The frontend's own security contact, at the address the standard for it names (docs/design.md SEC-31,
 * RFC 9116). Anyone may fetch it; it passes no sign-in door and reads nothing of a person.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\ShowSecurityContact;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// It opens no session: its answer may be kept by anyone for an hour (SEC-62), so it must carry nothing of
// one browser, and a session would set the cookie that names that browser's entry beside it.
Route::get(ShowSecurityContact::ADDRESS, ShowSecurityContact::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class])
    ->name('public.securityContact');
