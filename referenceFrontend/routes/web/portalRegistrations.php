<?php

/*
 * The person's page of their registrations (App\Http\Controllers\Portal\Registrations\ShowRegistrations),
 * behind the sign-in door, the form on it that cancels one, the one that sends a new class pass for one, and
 * the one that makes the address of the person's calendar feed.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Registrations\CancelRegistration;
use App\Http\Controllers\Portal\Registrations\MakeCalendarFeedAddress;
use App\Http\Controllers\Portal\Registrations\ReissuePass;
use App\Http\Controllers\Portal\Registrations\ShowRegistrations;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function (): void {
    Route::get('/registrations', ShowRegistrations::class)->name('registrations');
    Route::post('/registrations/{eventRegistrationId}/cancellation', CancelRegistration::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.cancel');
    Route::post('/registrations/{eventRegistrationId}/passes', ReissuePass::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.reissuePass');
    Route::post('/registrations/calendarFeedAddress', MakeCalendarFeedAddress::class)->name('registrations.makeCalendarFeedAddress');
});
