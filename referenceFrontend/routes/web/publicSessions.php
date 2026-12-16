<?php

/*
 * One session's own page (App\Http\Controllers\Public\Sessions\ShowSession), its id then the words of its
 * program's name and its day (docs/design.md POR-24): a page anyone may open, which a
 * line of the calendar opens over the calendar, in the public layout for a visitor and in the member's
 * for a person signed in. An address whose last part cannot be a session's id is no page at all. Beside
 * it, open to a visitor, the nonmember's side: the press that holds their seats, paying for them, finishing or
 * letting the seats go, letting them go to correct the email address typed, applying and removing a discount code, adding and taking off a donation, forgetting a registration made, and the page of its own that signs an agreement the held seats ask, for the person or their
 * child. Open to a visitor and to a person signed in, joining a full session's waiting list. Behind the
 * sign-in door, the member's forms: registering, with the discount code and the donation chosen on
 * the panel before it, canceling a registration, leaving the waiting list and
 * taking the seat it offers; a member signs each agreement on a page of its own (routes/web/portalAgreements.php).
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Join\MovedJoiningAgreement;
use App\Http\Controllers\Public\Sessions\ApplyPanelCode;
use App\Http\Controllers\Public\Sessions\ApplySessionPurchaseCode;
use App\Http\Controllers\Public\Sessions\CancelFromPanel;
use App\Http\Controllers\Public\Sessions\ChangeSessionPurchaseAddress;
use App\Http\Controllers\Public\Sessions\ClearPanelDonation;
use App\Http\Controllers\Public\Sessions\ClearSessionPurchaseDonation;
use App\Http\Controllers\Public\Sessions\FinishSessionPurchase;
use App\Http\Controllers\Public\Sessions\FinishWithSessionPurchase;
use App\Http\Controllers\Public\Sessions\JoinSessionWaitlist;
use App\Http\Controllers\Public\Sessions\LeaveSessionWaitlist;
use App\Http\Controllers\Public\Sessions\LetSeatsGo;
use App\Http\Controllers\Public\Sessions\MovedPurchaseAgreement;
use App\Http\Controllers\Public\Sessions\PayForSessionPurchase;
use App\Http\Controllers\Public\Sessions\RegisterForSession;
use App\Http\Controllers\Public\Sessions\RemovePanelCode;
use App\Http\Controllers\Public\Sessions\RemoveSessionPurchaseCode;
use App\Http\Controllers\Public\Sessions\SetPanelDonation;
use App\Http\Controllers\Public\Sessions\SetSessionPurchaseDonation;
use App\Http\Controllers\Public\Sessions\ShowPurchaseAgreement;
use App\Http\Controllers\Public\Sessions\ShowSession;
use App\Http\Controllers\Public\Sessions\SignPurchaseAgreement;
use App\Http\Controllers\Public\Sessions\StartSessionPurchase;
use App\Http\Controllers\Public\Sessions\TakeWaitlistSeat;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::get('/sessions/{sessionId}/{words?}', ShowSession::class)->where('sessionId', $id)->name('sessions.show');

Route::post('/sessions/{sessionId}/waitlist-entries', JoinSessionWaitlist::class)->where('sessionId', $id)->name('sessions.joinWaitlist');

Route::post('/sessions/{sessionId}/purchases', StartSessionPurchase::class)->where('sessionId', $id)->name('sessions.purchase');
Route::prefix('/sessions/{sessionId}/purchases/{purchaseId}')->where(['sessionId' => $id, 'purchaseId' => $id])->group(function (): void {
    $agreement = '/agreements/{documentId}/versions/{versionNumber}/attendees/{attendee}';
    $where = ['documentId' => Ids::PATTERN, 'versionNumber' => '[1-9][0-9]{0,8}', 'attendee' => '[0-9]'];
    Route::post('/completion', FinishSessionPurchase::class)->name('sessions.purchaseCompletion');
    Route::post('/cancellation', LetSeatsGo::class)->name('sessions.purchaseCancellation');
    Route::post('/checkouts', PayForSessionPurchase::class)->name('sessions.purchaseCheckout');
    Route::post('/address', ChangeSessionPurchaseAddress::class)->name('sessions.purchaseAddress');
    Route::post('/done', FinishWithSessionPurchase::class)->name('sessions.purchaseDone');
    Route::put('/discount-code', ApplySessionPurchaseCode::class)->name('sessions.purchaseDiscountCode');
    Route::delete('/discount-code', RemoveSessionPurchaseCode::class)->name('sessions.purchaseDiscountCodeRemove');
    Route::put('/donation', SetSessionPurchaseDonation::class)->name('sessions.purchaseDonation');
    Route::delete('/donation', ClearSessionPurchaseDonation::class)->name('sessions.purchaseDonationRemove');
    Route::get($agreement, ShowPurchaseAgreement::class)->where($where)->name('sessions.purchaseAgreement');
    Route::post($agreement.'/signature', SignPurchaseAgreement::class)->where($where)->name('sessions.purchaseSignature');
    Route::match(['GET', 'POST'], '/agreements/{oldKey}/versions/{versionNumber}/attendees/{attendee}/{signature?}', MovedPurchaseAgreement::class)
        ->where(['oldKey' => MovedJoiningAgreement::OLD_KEY, 'versionNumber' => '[1-9][0-9]{0,8}', 'attendee' => '[0-9]', 'signature' => 'signature'])->name('sessions.purchaseAgreementMoved');
});

Route::middleware(RequireSignIn::ALIAS)->group(function () use ($id): void {
    Route::post('/sessions/{sessionId}/registrations', RegisterForSession::class)->where('sessionId', $id)->name('sessions.register');
    Route::put('/sessions/{sessionId}/discount-code', ApplyPanelCode::class)->where('sessionId', $id)->name('sessions.discountCode');
    Route::delete('/sessions/{sessionId}/discount-code', RemovePanelCode::class)->where('sessionId', $id)->name('sessions.discountCodeRemove');
    Route::put('/sessions/{sessionId}/donation', SetPanelDonation::class)->where('sessionId', $id)->name('sessions.donation');
    Route::delete('/sessions/{sessionId}/donation', ClearPanelDonation::class)->where('sessionId', $id)->name('sessions.donationRemove');
    Route::post('/sessions/{sessionId}/registrations/{registrationId}/cancellation', CancelFromPanel::class)
        ->where(['sessionId' => $id, 'registrationId' => $id])->name('sessions.cancelRegistration');
    Route::delete('/sessions/{sessionId}/waitlist-entries/{sessionWaitlistEntryId}', LeaveSessionWaitlist::class)
        ->where(['sessionId' => $id, 'sessionWaitlistEntryId' => $id])->name('sessions.leaveWaitlist');
    Route::post('/sessions/{sessionId}/waitlist-entries/{sessionWaitlistEntryId}/purchases', TakeWaitlistSeat::class)
        ->where(['sessionId' => $id, 'sessionWaitlistEntryId' => $id])->name('sessions.takeWaitlistSeat');
});
