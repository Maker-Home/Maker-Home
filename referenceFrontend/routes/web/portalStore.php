<?php

/*
 * The member's Store (SVC-1, SVC-2, SVC-8, SVC-10, SVC-11, POR-20): the shop's page, each item's page, the
 * form of a donation whose giver chooses the amount, the page that buys an item at a price with what is
 * charged shown before the press, saving a card first where none is saved by the checkout page under
 * /checkout, the page that waits for the charge, ending a recurring item from the card Recurring and keeping
 * one that is included no more, and joining, leaving or turning down an offer of an item's waitlist. Every
 * route passes the sign-in door. App\Providers\PortalItemsServiceProvider adds the Store to the member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Store\BuyItem;
use App\Http\Controllers\Portal\Store\EndRecurringItem;
use App\Http\Controllers\Portal\Store\JoinItemWaitlist;
use App\Http\Controllers\Portal\Store\KeepRecurringItem;
use App\Http\Controllers\Portal\Store\LeaveItemWaitlist;
use App\Http\Controllers\Portal\Store\SaveCardToBuy;
use App\Http\Controllers\Portal\Store\SaveCardToKeep;
use App\Http\Controllers\Portal\Store\ShowBuyItem;
use App\Http\Controllers\Portal\Store\ShowGiveAmount;
use App\Http\Controllers\Portal\Store\ShowKeepRecurringItem;
use App\Http\Controllers\Portal\Store\ShowStore;
use App\Http\Controllers\Portal\Store\ShowStoreCharge;
use App\Http\Controllers\Portal\Store\ShowStoreItem;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;
$price = ['itemId' => $id, 'itemPriceId' => $id];

Route::prefix('portal/store')->middleware(RequireSignIn::ALIAS)->name('portal.store')->group(function () use ($id, $price): void {
    Route::get('/', ShowStore::class);
    Route::get('/charges/{chargeId}', ShowStoreCharge::class)->where('chargeId', $id)->name('.charge');
    Route::put('/recurring/{recurringItemId}/ending', EndRecurringItem::class)->where('recurringItemId', $id)->name('.end');
    Route::get('/recurring/{recurringItemId}/renewal', ShowKeepRecurringItem::class)->where('recurringItemId', $id)->name('.keep');
    Route::post('/recurring/{recurringItemId}/renewals', KeepRecurringItem::class)->where('recurringItemId', $id)->name('.keepIt');
    Route::post('/recurring/{recurringItemId}/method-saves', SaveCardToKeep::class)->where('recurringItemId', $id)->name('.keepSaveMethod');
    Route::delete('/waitlist-entries/{itemWaitlistEntryId}', LeaveItemWaitlist::class)->where('itemWaitlistEntryId', $id)->name('.leaveWaitlist');
    Route::get('/{itemId}', ShowStoreItem::class)->where('itemId', $id)->name('.item');
    Route::get('/{itemId}/gift', ShowGiveAmount::class)->where('itemId', $id)->name('.give');
    Route::post('/{itemId}/waitlist-entries', JoinItemWaitlist::class)->where('itemId', $id)->name('.joinWaitlist');
    Route::get('/{itemId}/prices/{itemPriceId}', ShowBuyItem::class)->where($price)->name('.buy');
    Route::post('/{itemId}/prices/{itemPriceId}/purchases', BuyItem::class)->where($price)->name('.buyIt');
    Route::post('/{itemId}/prices/{itemPriceId}/method-saves', SaveCardToBuy::class)->where($price)->name('.saveMethod');
});
