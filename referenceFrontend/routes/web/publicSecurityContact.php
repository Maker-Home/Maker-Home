<?php

/*
 * The frontend's own security contact, at the address the standard for it names (docs/design.md SEC-31,
 * RFC 9116). Anyone may fetch it; it passes no sign-in door and reads nothing of a person.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\ShowSecurityContact;
use Illuminate\Support\Facades\Route;

Route::get(ShowSecurityContact::ADDRESS, ShowSecurityContact::class)->name('public.securityContact');
