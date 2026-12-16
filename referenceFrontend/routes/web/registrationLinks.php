<?php

/*
 * The pages the two links in a registration's confirmation open (docs/design.md EVT-4, EVT-7, SEC-32): the
 * landings at /registrations/manage and /registrations/confirm-address, whose query carries the link's secret
 * once, as the server writes the links, which is exchanged and sent on; the registration's page, which shows
 * it and cancels it; and the page that confirms the address, with its press. A link that does not work is said
 * so at its own address. No route asks a sign-in: the link's token is the credential, and a call from these
 * pages carries it and never a signed-in person's token.
 */

declare(strict_types=1);

use App\ApiClient\SinglePurposeLinkType;
use App\Http\Controllers\Public\Registrations\CancelManagedRegistration;
use App\Http\Controllers\Public\Registrations\ConfirmAddress;
use App\Http\Controllers\Public\Registrations\OpenRegistrationLink;
use App\Http\Controllers\Public\Registrations\SendManagedRegistrationMessage;
use App\Http\Controllers\Public\Registrations\ShowConfirmAddress;
use App\Http\Controllers\Public\Registrations\ShowManagedRegistration;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = ['registrationId' => Ids::PATTERN];

Route::prefix('registrations')->name('registrationLinks.')->group(function () use ($id): void {
    Route::get('/manage', OpenRegistrationLink::class)->defaults(OpenRegistrationLink::TYPE, SinglePurposeLinkType::ManageRegistration->value)->name('manage');
    Route::get('/confirm-address', OpenRegistrationLink::class)->defaults(OpenRegistrationLink::TYPE, SinglePurposeLinkType::ConfirmRegistrationAddress->value)->name('confirm');
    Route::get('/{registrationId}', ShowManagedRegistration::class)->where($id)->name('show');
    Route::post('/{registrationId}/cancellation', CancelManagedRegistration::class)->where($id)->name('cancel');
    Route::post('/{registrationId}/messages', SendManagedRegistrationMessage::class)->where($id)->name('messages');
    Route::get('/{registrationId}/address-confirmation', ShowConfirmAddress::class)->where($id)->name('address');
    Route::post('/{registrationId}/address-confirmation', ConfirmAddress::class)->where($id)->name('confirmAddress');
});
