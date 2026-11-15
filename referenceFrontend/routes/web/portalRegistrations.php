<?php

/*
 * The person's page of their registrations (App\Http\Controllers\Portal\Registrations\ShowRegistrations),
 * behind the sign-in door, and the form on it that cancels one.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Registrations\CancelRegistration;
use App\Http\Controllers\Portal\Registrations\ShowRegistrations;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function (): void {
    Route::get('/registrations', ShowRegistrations::class)->name('registrations');
    Route::post('/registrations/{eventRegistrationId}/cancellation', CancelRegistration::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.cancel');
});
