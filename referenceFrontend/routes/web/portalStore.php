<?php

/*
 * The member's Store (docs/design.md POR-20, PAY-18, SVC-1, SVC-2, SVC-8, W-20): the shop's page with the
 * items and donations they can buy or give, and what of theirs recurs; each item's own page; the form
 * of a donation whose giver chooses the amount, which goes on to the page that gives it; the page that buys one at a price, with what is
 * charged shown before the press; the press that buys it; saving a card first where none is saved, by the
 * checkout page under /checkout (routes/web/checkout.php), which comes back to the page that buys it; the
 * page that waits for the charge; and ending a recurring item, which the card Recurring offers on the
 * Store, the Membership page and the Payments page, or keeping one no longer included with a plan, from a
 * modal the card opens, which charges for it where the server says so (SVC-11). Joining an item's waitlist, from the page of an item
 * whose every unit is taken, and leaving it, or turning down a unit offered from it, from that page or
 * the Store's card Offered to you (SVC-10). Every route passes the sign-in door.
 * App\Providers\PortalItemsServiceProvider adds the Store to the member's menu.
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
