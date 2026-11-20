<?php

/*
 * The person's page of their registrations (App\Http\Controllers\Portal\Registrations\ShowRegistrations),
 * behind the sign-in door, the form on it that cancels one, the one that sends a new class pass for one, and
 * the one that makes the address of the person's calendar feed; and a guardian's page of a child's
 * registrations (App\Http\Controllers\Portal\Registrations\ShowChildRegistrations), beside the child's page,
 * with the form on it that acknowledges the warning for the child's missed class.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Registrations\AcknowledgeChildNoShow;
use App\Http\Controllers\Portal\Registrations\CancelRegistration;
use App\Http\Controllers\Portal\Registrations\MakeCalendarFeedAddress;
use App\Http\Controllers\Portal\Registrations\ReissuePass;
use App\Http\Controllers\Portal\Registrations\ShowChildRegistrations;
use App\Http\Controllers\Portal\Registrations\ShowRegistrations;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function (): void {
    Route::get('/registrations', ShowRegistrations::class)->name('registrations');
    Route::post('/registrations/{eventRegistrationId}/cancellation', CancelRegistration::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.cancel');
    Route::post('/registrations/{eventRegistrationId}/passes', ReissuePass::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.reissuePass');
    Route::post('/registrations/calendarFeedAddress', MakeCalendarFeedAddress::class)->name('registrations.makeCalendarFeedAddress');
    Route::get('/profile/children/{personId}/registrations', ShowChildRegistrations::class)->where('personId', '[A-Za-z0-9]{22,64}')->name('profile.child.registrations');
    Route::put('/profile/children/{personId}/registrations/{eventRegistrationId}/noShowAcknowledgment', AcknowledgeChildNoShow::class)
        ->where(['personId' => '[A-Za-z0-9]{22,64}', 'eventRegistrationId' => '[A-Za-z0-9]{22,64}'])->name('profile.child.noShowAcknowledgment');
});
