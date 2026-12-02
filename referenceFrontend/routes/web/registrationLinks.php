<?php

/*
 * The pages the two links in a registration's confirmation open (docs/design.md EVT-4, EVT-7, SEC-32):
 * the landings at /registrations/manage and /registrations/confirmAddress, whose query carries the link's
 * secret once, as the server writes the links, which is exchanged and sent on; the registration's page,
 * which shows it and cancels it; the page that confirms the address, with its press; and the page that
 * says a link does not work. No route asks a sign-in: the link's token is the credential, and a call from
 * these pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\ApiClient\SinglePurposeLinkType;
use App\Http\Controllers\Public\Registrations\CancelManagedRegistration;
use App\Http\Controllers\Public\Registrations\ConfirmAddress;
use App\Http\Controllers\Public\Registrations\OpenRegistrationLink;
use App\Http\Controllers\Public\Registrations\SendManagedRegistrationMessage;
use App\Http\Controllers\Public\Registrations\ShowConfirmAddress;
use App\Http\Controllers\Public\Registrations\ShowManagedRegistration;
use App\Http\Controllers\Public\Registrations\ShowRegistrationLinkNotWorking;
use Illuminate\Support\Facades\Route;

$id = ['eventRegistrationId' => '[A-Za-z0-9]{22,64}'];

Route::prefix('registrations')->name('registrationLinks.')->group(function () use ($id): void {
    Route::get('/manage', OpenRegistrationLink::class)->defaults(OpenRegistrationLink::TYPE, SinglePurposeLinkType::ManageRegistration->value)->name('manage');
    Route::get('/confirmAddress', OpenRegistrationLink::class)->defaults(OpenRegistrationLink::TYPE, SinglePurposeLinkType::ConfirmRegistrationAddress->value)->name('confirm');
    Route::get('/notWorking', ShowRegistrationLinkNotWorking::class)->name('notWorking');
    Route::get('/{eventRegistrationId}', ShowManagedRegistration::class)->where($id)->name('show');
    Route::post('/{eventRegistrationId}/cancellation', CancelManagedRegistration::class)->where($id)->name('cancel');
    Route::post('/{eventRegistrationId}/messages', SendManagedRegistrationMessage::class)->where($id)->name('messages');
    Route::get('/{eventRegistrationId}/addressConfirmation', ShowConfirmAddress::class)->where($id)->name('address');
    Route::post('/{eventRegistrationId}/addressConfirmation', ConfirmAddress::class)->where($id)->name('confirmAddress');
});
