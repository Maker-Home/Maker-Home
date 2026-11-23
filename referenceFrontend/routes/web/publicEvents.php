<?php

/*
 * One event's own page (App\Http\Controllers\Public\Events\ShowEvent): a page anyone may open, which a
 * line of the calendar opens over the calendar, in the public layout for a visitor and in the member's
 * for a person signed in. An address whose last part cannot be an event's id is no page at all. Beside
 * it, open to a visitor, the nonmember's side: the press that holds their seats, paying for them, finishing or
 * letting the seats go, letting them go to correct the email address typed, applying and removing a discount code, adding and taking off a donation, forgetting a registration made, and the page of its own that signs an agreement the held seats ask, for the person or their
 * child. Open to a visitor and to a person signed in, joining a full event's waiting list. Behind the
 * sign-in door, the member's forms: registering, with the discount code and the donation chosen on
 * the panel before it, canceling a registration, leaving the waiting list and
 * taking the seat it offers; a member signs each agreement on a page of its own (routes/web/portalAgreements.php).
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Events\ApplyEventPurchaseCode;
use App\Http\Controllers\Public\Events\ApplyPanelCode;
use App\Http\Controllers\Public\Events\CancelFromPanel;
use App\Http\Controllers\Public\Events\ChangeEventPurchaseAddress;
use App\Http\Controllers\Public\Events\ClearEventPurchaseDonation;
use App\Http\Controllers\Public\Events\ClearPanelDonation;
use App\Http\Controllers\Public\Events\FinishEventPurchase;
use App\Http\Controllers\Public\Events\FinishWithEventPurchase;
use App\Http\Controllers\Public\Events\JoinEventWaitlist;
use App\Http\Controllers\Public\Events\LeaveEventWaitlist;
use App\Http\Controllers\Public\Events\LetSeatsGo;
use App\Http\Controllers\Public\Events\MovedPurchaseAgreement;
use App\Http\Controllers\Public\Events\PayForEventPurchase;
use App\Http\Controllers\Public\Events\RegisterForEvent;
use App\Http\Controllers\Public\Events\RemoveEventPurchaseCode;
use App\Http\Controllers\Public\Events\RemovePanelCode;
use App\Http\Controllers\Public\Events\SetEventPurchaseDonation;
use App\Http\Controllers\Public\Events\SetPanelDonation;
use App\Http\Controllers\Public\Events\ShowEvent;
use App\Http\Controllers\Public\Events\ShowPurchaseAgreement;
use App\Http\Controllers\Public\Events\SignPurchaseAgreement;
use App\Http\Controllers\Public\Events\StartEventPurchase;
use App\Http\Controllers\Public\Events\TakeWaitlistSeat;
use App\Http\Controllers\Public\Join\MovedJoiningAgreement;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::get('/events/{eventId}', ShowEvent::class)->where('eventId', $id)->name('events.event');

Route::post('/events/{eventId}/waitlistEntries', JoinEventWaitlist::class)->where('eventId', $id)->name('events.joinWaitlist');

Route::post('/events/{eventId}/purchases', StartEventPurchase::class)->where('eventId', $id)->name('events.purchase');
Route::prefix('/events/{eventId}/purchases/{purchaseId}')->where(['eventId' => $id, 'purchaseId' => $id])->group(function (): void {
    $agreement = '/agreements/{documentId}/versions/{versionNumber}/attendees/{attendee}';
    $where = ['documentId' => '[A-Za-z0-9]{22,64}', 'versionNumber' => '[1-9][0-9]{0,8}', 'attendee' => '[0-9]'];
    Route::post('/completion', FinishEventPurchase::class)->name('events.purchaseCompletion');
    Route::post('/cancellation', LetSeatsGo::class)->name('events.purchaseCancellation');
    Route::post('/checkouts', PayForEventPurchase::class)->name('events.purchaseCheckout');
    Route::post('/address', ChangeEventPurchaseAddress::class)->name('events.purchaseAddress');
    Route::post('/done', FinishWithEventPurchase::class)->name('events.purchaseDone');
    Route::put('/discountCode', ApplyEventPurchaseCode::class)->name('events.purchaseDiscountCode');
    Route::delete('/discountCode', RemoveEventPurchaseCode::class)->name('events.purchaseDiscountCodeRemove');
    Route::put('/donation', SetEventPurchaseDonation::class)->name('events.purchaseDonation');
    Route::delete('/donation', ClearEventPurchaseDonation::class)->name('events.purchaseDonationRemove');
    Route::get($agreement, ShowPurchaseAgreement::class)->where($where)->name('events.purchaseAgreement');
    Route::post($agreement.'/signature', SignPurchaseAgreement::class)->where($where)->name('events.purchaseSignature');
    Route::match(['GET', 'POST'], '/agreements/{oldKey}/versions/{versionNumber}/attendees/{attendee}/{signature?}', MovedPurchaseAgreement::class)
        ->where(['oldKey' => MovedJoiningAgreement::OLD_KEY, 'versionNumber' => '[1-9][0-9]{0,8}', 'attendee' => '[0-9]', 'signature' => 'signature'])->name('events.purchaseAgreementMoved');
});

Route::middleware(RequireSignIn::ALIAS)->group(function () use ($id): void {
    Route::post('/events/{eventId}/registrations', RegisterForEvent::class)->where('eventId', $id)->name('events.register');
    Route::put('/events/{eventId}/discountCode', ApplyPanelCode::class)->where('eventId', $id)->name('events.discountCode');
    Route::delete('/events/{eventId}/discountCode', RemovePanelCode::class)->where('eventId', $id)->name('events.discountCodeRemove');
    Route::put('/events/{eventId}/donation', SetPanelDonation::class)->where('eventId', $id)->name('events.donation');
    Route::delete('/events/{eventId}/donation', ClearPanelDonation::class)->where('eventId', $id)->name('events.donationRemove');
    Route::post('/events/{eventId}/registrations/{eventRegistrationId}/cancellation', CancelFromPanel::class)
        ->where(['eventId' => $id, 'eventRegistrationId' => $id])->name('events.cancelRegistration');
    Route::delete('/events/{eventId}/waitlistEntries/{eventWaitlistEntryId}', LeaveEventWaitlist::class)
        ->where(['eventId' => $id, 'eventWaitlistEntryId' => $id])->name('events.leaveWaitlist');
    Route::post('/events/{eventId}/waitlistEntries/{eventWaitlistEntryId}/purchases', TakeWaitlistSeat::class)
        ->where(['eventId' => $id, 'eventWaitlistEntryId' => $id])->name('events.takeWaitlistSeat');
});
