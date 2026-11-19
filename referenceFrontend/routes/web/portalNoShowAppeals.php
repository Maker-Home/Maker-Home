<?php

/*
 * Appeal, for a person's own no-show or their child's (docs/design.md EVT-22): the form's own page, which
 * the home's To finish and the person's registrations open in the modal, and its Send appeal. Every route
 * here passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\NoShows\SendNoShowAppeal;
use App\Http\Controllers\Portal\NoShows\ShowNoShowAppeal;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/noShows')->middleware(RequireSignIn::ALIAS)->name('portal.noShowAppeal.')->group(function (): void {
    Route::get('/{eventRegistrationId}/appeal', ShowNoShowAppeal::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('show');
    Route::post('/{eventRegistrationId}/appeal', SendNoShowAppeal::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('send');
});
