<?php

/*
 * The person's page of their registrations (App\Http\Controllers\Portal\Registrations\ShowRegistrations),
 * behind the sign-in door, the form on it that cancels one, the one that sends a new class pass for one, and
 * the one that makes the address of the person's calendar feed; and a guardian's page of a child's
 * registrations (App\Http\Controllers\Portal\Registrations\ShowChildRegistrations), beside the child's page,
 * with the form on it that acknowledges the warning for the child's missed class. And Change option, the form
 * that changes a registration's option from those pages, an admin's and an instructor's, and the page that shows
 * the code a person scans to pay for a dearer one. And the messages about a registration with its class's
 * instructors, with Send (EVT-46).
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Registrations\AcknowledgeChildNoShow;
use App\Http\Controllers\Portal\Registrations\CancelRegistration;
use App\Http\Controllers\Portal\Registrations\ChangePricingLevel;
use App\Http\Controllers\Portal\Registrations\MakeCalendarFeedAddress;
use App\Http\Controllers\Portal\Registrations\ReissuePass;
use App\Http\Controllers\Portal\Registrations\SendRegistrationMessage;
use App\Http\Controllers\Portal\Registrations\ShowChangePricingLevel;
use App\Http\Controllers\Portal\Registrations\ShowChildRegistrations;
use App\Http\Controllers\Portal\Registrations\ShowOptionPaymentCode;
use App\Http\Controllers\Portal\Registrations\ShowRegistrationMessages;
use App\Http\Controllers\Portal\Registrations\ShowRegistrations;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function (): void {
    Route::get('/registrations', ShowRegistrations::class)->name('registrations');
    Route::post('/registrations/{eventRegistrationId}/cancellation', CancelRegistration::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.cancel');
    Route::post('/registrations/{eventRegistrationId}/passes', ReissuePass::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.reissuePass');
    Route::post('/registrations/calendarFeedAddress', MakeCalendarFeedAddress::class)->name('registrations.makeCalendarFeedAddress');
    Route::get('/registrations/{eventRegistrationId}/option', ShowChangePricingLevel::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.option');
    Route::post('/registrations/{eventRegistrationId}/option', ChangePricingLevel::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.changeOption');
    Route::get('/registrations/{eventRegistrationId}/messages', ShowRegistrationMessages::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.messages');
    Route::post('/registrations/{eventRegistrationId}/messages', SendRegistrationMessage::class)->where('eventRegistrationId', '[A-Za-z0-9]{22,64}')->name('registrations.messages.send');
    Route::get('/registrations/optionPayments/{purchaseId}', ShowOptionPaymentCode::class)->where('purchaseId', '[A-Za-z0-9]{22,64}')->name('registrations.optionCode');
    Route::get('/profile/children/{personId}/registrations', ShowChildRegistrations::class)->where('personId', '[A-Za-z0-9]{22,64}')->name('profile.child.registrations');
    Route::put('/profile/children/{personId}/registrations/{eventRegistrationId}/noShowAcknowledgment', AcknowledgeChildNoShow::class)
        ->where(['personId' => '[A-Za-z0-9]{22,64}', 'eventRegistrationId' => '[A-Za-z0-9]{22,64}'])->name('profile.child.noShowAcknowledgment');
});
