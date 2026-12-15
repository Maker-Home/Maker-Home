<?php

/*
 * The page the session pass's link opens (docs/design.md EVT-33): /registrations/pass, whose query names the
 * session and whose pass is the part of the address after `#`, which no server sees. It asks no sign-in.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Registrations\ShowRegistrationPass;
use Illuminate\Support\Facades\Route;

Route::get('/registrations/pass', ShowRegistrationPass::class)->name('registrationPass.show');
