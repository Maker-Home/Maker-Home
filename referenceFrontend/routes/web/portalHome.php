<?php

/*
 * What the member's home offers beyond the page itself (routes/web/portal.php holds the page): sending
 * again the link that confirms the person's address for messages, from the card of what is left to
 * finish. Every route here passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Home\SendEmailConfirmationLink;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.home.')->group(function (): void {
    Route::post('/emailConfirmationLinks', SendEmailConfirmationLink::class)->name('emailLink');
});
