<?php

/*
 * The pages a mailing list's emails lead to (docs/design.md MSG-5, SEC-32, SEC-14), for a person who need
 * not be signed in: the two landings at /lists/confirm and /lists/manage, whose query carries the link's
 * secret once, as the server writes the link, which is exchanged and sent on; the page that confirms a
 * sign-up, with its press; the page that chooses what an address is sent, with its presses; and the page
 * that says a link does not work. No route asks a sign-in: the link's token is the credential, and a call
 * from these pages carries it and never a signed-in person's token. The one-click unsubscribe a mail
 * application sends goes to the API itself, and passes no page here.
 */

declare(strict_types=1);

use App\ApiClient\SinglePurposeLinkType;
use App\Http\Controllers\Public\Lists\ChangeAddressSubscriptions;
use App\Http\Controllers\Public\Lists\ConfirmListSubscription;
use App\Http\Controllers\Public\Lists\OpenListLink;
use App\Http\Controllers\Public\Lists\ShowAddressSubscriptions;
use App\Http\Controllers\Public\Lists\ShowListConfirmation;
use App\Http\Controllers\Public\Lists\ShowListLinkNotWorking;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';

Route::prefix('lists')->name('lists.')->group(function () use ($id): void {
    Route::get('/confirm', OpenListLink::class)->defaults(OpenListLink::TYPE, SinglePurposeLinkType::ConfirmSubscription->value)->name('landConfirm');
    Route::get('/manage', OpenListLink::class)->defaults(OpenListLink::TYPE, SinglePurposeLinkType::ManageSubscriptions->value)->name('landManage');
    Route::get('/notWorking', ShowListLinkNotWorking::class)->name('notWorking');
    Route::get('/confirmations/{requestId}', ShowListConfirmation::class)->where('requestId', $id)->name('confirmation');
    Route::post('/confirmations/{requestId}', ConfirmListSubscription::class)->where('requestId', $id)->name('confirm');
    Route::get('/addresses/{addressId}', ShowAddressSubscriptions::class)->where('addressId', $id)->name('address');
    Route::put('/addresses/{addressId}', ChangeAddressSubscriptions::class)->where('addressId', $id)->name('change');
});
