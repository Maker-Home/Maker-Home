<?php

/*
 * What the member's home offers beyond the page itself (routes/web/portal.php holds the page), from the
 * card of what is left to finish: sending again the link that confirms the person's address for messages,
 * and acknowledging the warning for a missed class. Every route here passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Home\AcknowledgeNoShow;
use App\Http\Controllers\Portal\Home\SendEmailConfirmationLink;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.home.')->group(function (): void {
    Route::post('/emailConfirmationLinks', SendEmailConfirmationLink::class)->name('emailLink');
    Route::put('/noShows/{eventRegistrationId}/acknowledgment', AcknowledgeNoShow::class)->name('noShowAcknowledgment');
});
