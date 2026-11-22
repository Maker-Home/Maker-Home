<?php

/*
 * The part of a member's profile beyond their contact details (docs/design.md MEM-13): the person's own
 * picture, which the account mark in the header draws. The photo and the values of the fields the
 * organization defines for itself are set on the form of the details. Every route passes the sign-in
 * door, and each is named under the profile's route, so the menu marks the profile while one is open. The
 * profile itself is routes/web/portal.php.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Profile\ShowOwnPhoto;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/profile')->middleware(RequireSignIn::ALIAS)->name('portal.profile.')->group(function (): void {
    Route::get('/photo', ShowOwnPhoto::class)->name('photo');
});
